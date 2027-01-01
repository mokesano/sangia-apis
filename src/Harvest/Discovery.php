<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Sangia\Api\Config\Config;
use Throwable;

/**
 * Penemuan peneliti baru: ORCID rekan penulis (dari kontributor karya yang baru dirayapi — ORCID,
 * Crossref) yang belum ada di tabel researchers dimasukkan ke antrean harvester (sumber
 * "discovery", prioritas rendah), sehingga basis data terus bertambah dari jaringan penulis.
 *
 * Batas per putaran: HARVEST_DISCOVERY_PER_TICK (bawaan 50; 0 = mati). publication_authors hanya
 * menyimpan ORCID peneliti yang sudah dikenal (kunci asing), jadi penemuan dilakukan saat karya
 * diproses, bukan dari tabel itu.
 */
final class Discovery
{
    private static int $used = 0;

    public static function reset(): void
    {
        self::$used = 0;
    }

    public static function used(): int
    {
        return self::$used;
    }

    /** @param list<array> $works karya hasil OrcidSource::enrich (contributors[].orcid) */
    public static function fromWorks(PDO $pdo, HarvestQueue $queue, array $works, ?string $except = null): int
    {
        $limit = (int) Config::get('HARVEST_DISCOVERY_PER_TICK', '50');
        if ($limit <= 0 || self::$used >= $limit) {
            return 0;
        }
        $found = [];
        foreach ($works as $w) {
            foreach ((array) ($w['contributors'] ?? []) as $c) {
                $o = is_string($c['orcid'] ?? null) && preg_match('/(\d{4}-\d{4}-\d{4}-\d{3}[\dX])/i', $c['orcid'], $m) ? strtoupper($m[1]) : null;
                if ($o !== null && $o !== $except && HarvestQueue::validOrcid($o)) {
                    $found[$o] = true;
                }
            }
        }
        if ($found === []) {
            return 0;
        }
        $ids = array_keys($found);
        try {
            $st = $pdo->prepare('SELECT orcid FROM researchers WHERE orcid IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $known = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
            // juga lewati yang pernah dicoba (berhasil/gagal) agar tidak diantre berulang
            $st = $pdo->prepare('SELECT DISTINCT identifier FROM ' . HarvestSchema::JOBS . " WHERE job_type = 'orcid' AND identifier IN ("
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $known += array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
        } catch (Throwable $e) {
            error_log('[Discovery] ' . $e->getMessage());
            return 0;
        }
        $n = 0;
        foreach ($ids as $o) {
            if (isset($known[$o]) || self::$used >= $limit) {
                continue;
            }
            try {
                if (!$queue->enqueue('orcid', $o, 2, 'discovery')['duplicate']) {
                    $n++;
                    self::$used++;
                }
            } catch (Throwable) {
            }
        }
        return $n;
    }
}
