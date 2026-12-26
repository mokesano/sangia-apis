<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest\Tasks;

use PDO;
use Sangia\Api\Config\Config;
use Sangia\Api\Harvest\CitationStore;
use Sangia\Api\Harvest\Discovery;
use Sangia\Api\Harvest\HarvestQueue;
use Sangia\Api\Harvest\HarvestSchema;
use Sangia\Api\Harvest\OrcidSource;
use Sangia\Api\Harvest\ResearchStore;
use Sangia\Api\Harvest\SdgSettings;
use Throwable;

/**
 * Tugas harvester "expand": karya pengutip dan karya rujukan (citation_links) yang belum ada di
 * publications dijadikan artikel — metadata Crossref (judul, jurnal, penerbit, tahun, penulis,
 * abstrak; abstrak cadangan OpenAlex/Semantic Scholar) + klasifikasi SDG dengan pengaturan admin
 * Sciecola — sehingga jumlah artikel terus bertambah dari hasil perayapan kutipan & referensi.
 * Artikel baru ikut diperiksa kutipannya oleh tugas "citations" (jaringan meluas).
 *
 * Laju: HARVEST_EXPAND_PER_TICK DOI per putaran (bawaan 50; 0 = mati). DOI yang tidak dikenal
 * Crossref dicatat di harvest_seen_dois dan baru dicoba lagi setelah RETRY_DAYS.
 */
final class ExpandTask
{
    public const BATCH = 10;
    private const RETRY_DAYS = 90;

    /** DOI yang sudah diperiksa dalam putaran ini (batas HARVEST_EXPAND_PER_TICK per putaran). */
    private static int $used = 0;

    public static function reset(): void
    {
        self::$used = 0;
    }

    public function __construct(private PDO $pdo, private ResearchStore $store, private SdgSettings $sdg, private HarvestQueue $queue)
    {
    }

    /** @return list<array{doi:string,title:?string}> */
    public function candidates(int $limit): array
    {
        $st = $this->pdo->prepare("SELECT x.doi, MAX(x.title) AS title FROM (
                SELECT citing_doi AS doi, citing_title AS title FROM " . CitationStore::LINKS . "
                UNION ALL
                SELECT cited_doi AS doi, cited_title AS title FROM " . CitationStore::LINKS . "
            ) x
            WHERE NOT EXISTS (SELECT 1 FROM publications p WHERE p.doi = x.doi)
              AND NOT EXISTS (SELECT 1 FROM " . HarvestSchema::SEEN . " s WHERE s.doi = x.doi AND s.checked_at > ?)
            GROUP BY x.doi LIMIT " . max(1, $limit));
        $st->execute([date('Y-m-d H:i:s', time() - self::RETRY_DAYS * 86400)]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function step(float $budget): array
    {
        $limit = (int) Config::get('HARVEST_EXPAND_PER_TICK', '50');
        if ($limit <= 0) {
            return ['ran' => false, 'skipped' => 'dimatikan (HARVEST_EXPAND_PER_TICK=0)'];
        }
        $limit -= self::$used;
        if ($limit <= 0) {
            return ['ran' => false]; // batas per putaran tercapai
        }
        $cand = $this->candidates($limit);
        if ($cand === []) {
            return ['ran' => false];
        }
        $deadline = microtime(true) + $budget;
        $out = ['ran' => true, 'checked' => 0, 'added' => 0, 'not_found' => 0, 'sdg_rows' => 0, 'discovered' => 0];
        $key = 'sciecola';
        $version = $this->sdg->version($key);
        foreach (array_chunk($cand, self::BATCH) as $chunk) {
            if (microtime(true) > $deadline - 10) {
                break;
            }
            $stubs = array_map(static fn ($c) => ['doi' => (string) $c['doi'], 'title' => (string) ($c['title'] ?? ''), 'put_code' => null], $chunk);
            $works = OrcidSource::enrich('', $stubs);
            $keep = [];
            foreach ($works as $w) {
                $out['checked']++;
                self::$used++;
                $doi = ResearchStore::normalizeDoi((string) $w['doi']);
                if (empty($w['found']) || trim((string) $w['title']) === '') {
                    $this->seen($doi, 'not_found');
                    $out['not_found']++;
                    continue;
                }
                unset($w['found']);
                $w += $this->sdg->classify($key, (string) $w['title'], (string) $w['abstract']);
                $w['harvest_origin'] = 'citation_graph';
                $keep[] = $w;
                $this->seen($doi, 'added');
            }
            if ($keep !== []) {
                try {
                    $rec = $this->store->storeWorks($keep, null, $version);
                    $out['added'] += (int) $rec['publications'];
                    $out['sdg_rows'] += (int) $rec['sdg_rows'];
                } catch (Throwable $e) {
                    $out['error'] = mb_substr($e->getMessage(), 0, 200);
                    break;
                }
                $out['discovered'] += Discovery::fromWorks($this->pdo, $this->queue, $keep);
            }
        }
        return $out;
    }

    private function seen(string $doi, string $status): void
    {
        if ($doi === '') {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $up = $this->pdo->prepare('UPDATE ' . HarvestSchema::SEEN . ' SET status = ?, checked_at = ? WHERE doi = ?');
        $up->execute([$status, $now, $doi]);
        if ($up->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO ' . HarvestSchema::SEEN . ' (doi, status, checked_at) VALUES (?, ?, ?)')->execute([$doi, $status, $now]);
        }
    }
}
