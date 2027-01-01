<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest\Tasks;

use PDO;
use Sangia\Api\Config\Config;
use Sangia\Api\Harvest\AffiliationSchema;
use Sangia\Api\Harvest\InstitutionRegistry;
use Sangia\Api\Harvest\Ror;

/**
 * Tugas harvester "ror": menyinkronkan tabel institutions dengan ROR agar satu organisasi hanya
 * punya satu institusi di Sciecola (mis. "Universitas Hasanuddin" = "Hasanuddin University").
 *
 *   1. refresh  institusi ber-ROR yang belum/lama (REFRESH_DAYS) disinkronkan: nama kanonik ROR,
 *               akronim, negara, kota, situs, nama lain (institution_aliases). ROR yang ditarik
 *               (withdrawn) dengan penerus digantikan penerusnya.
 *   2. match    institusi tanpa ROR (mis. dari afiliasi ORCID): nama dicocokkan ke ROR
 *               (?affiliation=…, hanya hasil "chosen"); negara harus sama bila keduanya diketahui.
 *   3. raw      teks afiliasi artikel tanpa ROR (publication_affiliations) dicocokkan ke ROR dan
 *               ditautkan ke institusinya; afiliasi tampilan peneliti terkait diperbarui.
 * Institusi yang ternyata ber-ROR sama digabung (InstitutionRegistry::merge, merged_into).
 * Yang tidak ditemukan dicoba lagi setelah RETRY_DAYS.
 *
 * Laju: HARVEST_ROR_PER_TICK permintaan ROR per putaran (bawaan 40 — di bawah batas ROR tanpa
 * Client-Id, 50 per 5 menit; dengan ROR_CLIENT_ID boleh dinaikkan). 0 = mati.
 */
final class RorTask
{
    private const GROUP = 10;
    private const REFRESH_DAYS = 180;
    private const RETRY_DAYS = 90;

    /** Permintaan ROR yang sudah dipakai di putaran ini. */
    private static int $used = 0;

    private InstitutionRegistry $registry;

    public static function reset(): void
    {
        self::$used = 0;
    }

    public static function limit(): int
    {
        return max(0, (int) Config::get('HARVEST_ROR_PER_TICK', '40'));
    }

    public function __construct(private PDO $pdo)
    {
        AffiliationSchema::ensure($pdo);
        $this->registry = new InstitutionRegistry($pdo);
    }

    public function pending(): array
    {
        $one = function (string $sql, array $p): int {
            $st = $this->pdo->prepare($sql);
            $st->execute($p);
            return (int) $st->fetchColumn();
        };
        return [
            'refresh' => $one('SELECT COUNT(*) FROM institutions WHERE ror_id IS NOT NULL AND merged_into IS NULL AND (ror_checked_at IS NULL OR ror_checked_at < ?)', [$this->ago(self::REFRESH_DAYS)]),
            'match'   => $one('SELECT COUNT(*) FROM institutions WHERE ror_id IS NULL AND merged_into IS NULL AND (ror_checked_at IS NULL OR ror_checked_at < ?)', [$this->ago(self::RETRY_DAYS)]),
            'raw'     => count($this->rawCandidates(1000)),
        ];
    }

    public function step(float $budget): array
    {
        $limit = self::limit();
        if ($limit === 0) {
            return ['ran' => false, 'skipped' => 'HARVEST_ROR_PER_TICK = 0'];
        }
        if (self::$used >= $limit) {
            return ['ran' => false];
        }
        $deadline = microtime(true) + $budget;
        $out = ['ran' => false, 'synced' => 0, 'matched' => 0, 'merged' => 0, 'not_found' => 0, 'raw_linked' => 0, 'researchers' => 0];

        // 1. institusi ber-ROR
        while (microtime(true) < $deadline - 5 && ($n = $this->room()) > 0) {
            $st = $this->pdo->prepare(
                'SELECT id, ror_id FROM institutions WHERE ror_id IS NOT NULL AND merged_into IS NULL
                   AND (ror_checked_at IS NULL OR ror_checked_at < ?) ORDER BY CASE WHEN ror_checked_at IS NULL THEN 0 ELSE 1 END, id LIMIT ' . $n
            );
            $st->execute([$this->ago(self::REFRESH_DAYS)]);
            $rows = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            if ($rows === []) {
                break;
            }
            $out['ran'] = true;
            $orgs = Ror::fetch(array_values($rows));
            self::$used += count($rows);
            if ($this->rateLimited($out)) {
                break;
            }
            foreach ($rows as $id => $ror) {
                $norm = Ror::normalizeId((string) $ror);
                $org = $norm !== null ? ($orgs[$norm] ?? null) : null;
                if ($org === null) {
                    if ($norm === null || (Ror::$lastCodes[$norm] ?? 0) === 404) {
                        $this->markChecked((int) $id, 'not_found');
                        $out['not_found']++;
                    }
                    continue; // gagal jaringan: dicoba lagi
                }
                if ($org['status'] === 'withdrawn' && $org['successor'] !== null && $this->room() > 0) {
                    $succ = Ror::fetch([$org['successor']])[$org['successor']] ?? null;
                    self::$used++;
                    if ($succ !== null) {
                        $org = $succ;
                    }
                }
                $before = $this->registry->byRor($org['ror_id']);
                $this->registry->applyRor((int) $id, $org);
                $out['synced']++;
                if ($before !== null && $before !== (int) $id) {
                    $out['merged']++;
                }
            }
        }

        // 2. institusi tanpa ROR (yang punya peneliti didahulukan)
        while (microtime(true) < $deadline - 5 && ($n = $this->room()) > 0) {
            $st = $this->pdo->prepare(
                'SELECT i.id, i.name, i.country FROM institutions i
                 WHERE i.ror_id IS NULL AND i.merged_into IS NULL AND (i.ror_checked_at IS NULL OR i.ror_checked_at < ?)
                 ORDER BY CASE WHEN EXISTS (SELECT 1 FROM researchers r WHERE r.institution_id = i.id) THEN 0 ELSE 1 END, i.id
                 LIMIT ' . min($n, self::GROUP)
            );
            $st->execute([$this->ago(self::RETRY_DAYS)]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $out['ran'] = true;
            $texts = [];
            foreach ($rows as $r) {
                $texts['i' . $r['id']] = (string) $r['name'];
            }
            $res = Ror::match($texts);
            self::$used += count($texts);
            if ($this->rateLimited($out)) {
                break;
            }
            foreach ($rows as $r) {
                $org = $res['i' . $r['id']] ?? null;
                if ($org === null) {
                    continue; // gagal jaringan
                }
                $country = strtoupper((string) ($r['country'] ?? ''));
                if ($org === false || ($country !== '' && $org['country'] !== null && $org['country'] !== $country)) {
                    $this->markChecked((int) $r['id'], 'not_found');
                    $out['not_found']++;
                    continue;
                }
                $before = $this->registry->byRor($org['ror_id']);
                $this->registry->applyRor((int) $r['id'], $org);
                $out['matched']++;
                if ($before !== null && $before !== (int) $r['id']) {
                    $out['merged']++;
                }
            }
        }

        // 3. teks afiliasi artikel tanpa ROR
        $touched = [];
        while (microtime(true) < $deadline - 5 && ($n = $this->room()) > 0) {
            $raws = $this->rawCandidates(min($n, self::GROUP));
            if ($raws === []) {
                break;
            }
            $out['ran'] = true;
            $texts = [];
            foreach ($raws as $i => $raw) {
                $texts['r' . $i] = $raw;
            }
            $res = Ror::match($texts);
            self::$used += count($texts);
            if ($this->rateLimited($out)) {
                break;
            }
            foreach ($raws as $i => $raw) {
                $org = $res['r' . $i] ?? null;
                if ($org === null) {
                    continue;
                }
                $this->markRaw($raw, $org === false ? 'not_found' : 'ok', $org === false ? null : $org['ror_id']);
                if ($org === false) {
                    $out['not_found']++;
                    continue;
                }
                $inst = $this->registry->applyRor($this->registry->forRor($org['ror_id'], $org['name'], $org['country']), $org);
                $st = $this->pdo->prepare('SELECT DISTINCT orcid FROM ' . AffiliationSchema::AFFIL . ' WHERE institution_id IS NULL AND raw_name = ? AND orcid IS NOT NULL');
                $st->execute([$raw]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $o) {
                    $touched[(string) $o] = true;
                }
                $this->pdo->prepare('UPDATE ' . AffiliationSchema::AFFIL . ' SET institution_id = ?, ror_id = ? WHERE institution_id IS NULL AND raw_name = ?')
                    ->execute([$inst, $org['ror_id'], $raw]);
                $out['raw_linked']++;
            }
        }
        foreach (array_keys($touched) as $orcid) {
            if (AffiliationTask::refresh($this->pdo, $this->registry, (string) $orcid)) {
                $out['researchers']++;
            }
        }
        return $out;
    }

    /** @return list<string> */
    private function rawCandidates(int $limit): array
    {
        $st = $this->pdo->prepare(
            'SELECT DISTINCT pa.raw_name FROM ' . AffiliationSchema::AFFIL . ' pa
             WHERE pa.institution_id IS NULL AND pa.raw_name IS NOT NULL AND pa.raw_name <> \'\' AND pa.orcid IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM ' . AffiliationSchema::RAW . ' m WHERE m.raw_name = pa.raw_name AND m.checked_at > ?)
             LIMIT ' . max(1, $limit)
        );
        $st->execute([$this->ago(self::RETRY_DAYS)]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function markRaw(string $raw, string $status, ?string $ror): void
    {
        $h = self::hash($raw);
        $this->pdo->prepare('DELETE FROM ' . AffiliationSchema::RAW . ' WHERE raw_hash = ?')->execute([$h]);
        $this->pdo->prepare('INSERT INTO ' . AffiliationSchema::RAW . ' (raw_hash, raw_name, status, ror_id, checked_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$h, mb_substr($raw, 0, 500), $status, $ror, date('Y-m-d H:i:s')]);
    }

    private function markChecked(int $id, string $status): void
    {
        $this->pdo->prepare('UPDATE institutions SET ror_checked_at = ?, ror_status = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s'), $status, $id]);
    }

    private function rateLimited(array &$out): bool
    {
        if (in_array(429, Ror::$lastCodes, true)) {
            self::$used = PHP_INT_MAX >> 1; // berhenti sampai putaran berikutnya
            $out['error'] = 'ROR HTTP 429 — jatah permintaan habis; dilanjutkan putaran berikutnya (isi ROR_CLIENT_ID untuk batas lebih besar)';
            return true;
        }
        return false;
    }

    private function room(): int
    {
        return max(0, min(self::GROUP, self::limit() - self::$used));
    }

    private function ago(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private static function hash(string $raw): string
    {
        return sha1(InstitutionRegistry::key($raw));
    }
}
