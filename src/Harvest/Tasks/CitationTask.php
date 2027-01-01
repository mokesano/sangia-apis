<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest\Tasks;

use PDO;
use Sangia\Api\Harvest\CitationStore;
use Sangia\Core\Modules\Citation\CitationBatchModule;
use Throwable;

/**
 * Tugas harvester "citations" dan "citing" — dahulu Sciecola\Citation\CitationEnricher yang
 * dijalankan cron aplikasi Sciecola lewat HTTP. Kini dikerjakan sangia-apis sendiri dengan memanggil
 * modulnya langsung (CitationBatchModule, tanpa HTTP) dan menyimpan ke database bersama.
 *
 *   citations()  setiap artikel di publications diperiksa per BATCH DOI (OpenAlex + Crossref):
 *                jumlah kutipan per sumber, referensi, halaman pertama pengutip (citation_links).
 *                Urutan: belum pernah diperiksa (terbaru dulu), lalu yang lebih tua dari REFRESH_DAYS
 *                (tidak dikenal sumber: NOT_FOUND_DAYS).
 *   citing()     melanjutkan pengutip yang masih punya halaman (publications.citing_cursor) sampai
 *                lengkap — tanpa batas jumlah pengutip.
 *
 * Jeda 429: bila OpenAlex menolak karena jatah, kedua tugas dijeda sampai retry_after (bawaan
 * PAUSE_DEFAULT) — penanda di writable/openalex_pause.json.
 */
final class CitationTask
{
    public const BATCH           = 25;
    private const REFRESH_DAYS   = 30;
    private const NOT_FOUND_DAYS = 90;
    private const CITING_PAGES   = 5;
    private const PAUSE_DEFAULT  = 3600;
    private const PAUSE_MAX      = 86400;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<string> */
    public function candidates(int $limit = self::BATCH): array
    {
        $limit = max(1, $limit);
        $dois = $this->pdo->query(
            "SELECT doi FROM publications WHERE citations_crawled_at IS NULL ORDER BY created_at DESC, doi LIMIT {$limit}"
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count($dois) < $limit) {
            $st = $this->pdo->prepare(
                "SELECT doi FROM publications
                 WHERE (citation_crawl_status = 'ok' AND citations_crawled_at < ?)
                    OR (citation_crawl_status <> 'ok' AND citations_crawled_at < ?)
                 ORDER BY citations_crawled_at, doi LIMIT " . ($limit - count($dois))
            );
            $st->execute([
                date('Y-m-d H:i:s', time() - self::REFRESH_DAYS * 86400),
                date('Y-m-d H:i:s', time() - self::NOT_FOUND_DAYS * 86400),
            ]);
            $dois = array_merge($dois, $st->fetchAll(PDO::FETCH_COLUMN));
        }
        return array_values(array_unique(array_map('strval', $dois)));
    }

    public static function pausedUntil(): ?int
    {
        $j = json_decode((string) @file_get_contents(self::pauseFile()), true);
        $until = is_array($j) ? (int) ($j['until'] ?? 0) : 0;
        return $until > time() ? $until : null;
    }

    /** Batch kutipan; dipanggil berulang selama waktu putaran masih ada. */
    public function citations(float $budget): array
    {
        if (($until = self::pausedUntil()) !== null) {
            return self::pausedResult($until);
        }
        $deadline = microtime(true) + $budget;
        $out = ['ran' => false, 'checked' => 0, 'found' => 0, 'not_found' => 0, 'links' => 0];
        $store = new CitationStore($this->pdo);
        while (microtime(true) < $deadline - 15) { // satu batch bisa ±10–40 detik
            $valid = [];
            foreach ($this->candidates() as $d) {
                $c = CitationStore::doi($d);
                if ($c === '') {
                    $store->markPublication($d, 'invalid');
                    continue;
                }
                $valid[$c] = $d;
            }
            if ($valid === []) {
                break;
            }
            $out['ran'] = true;
            $data = (new CitationBatchModule())->getBatch(array_keys($valid), ['references' => true, 'citing' => true]);
            if (($data['status'] ?? '') !== 'success') {
                $code = (int) ($data['code'] ?? 0);
                if ($code === 429) {
                    $until = self::pause($data);
                    $out['error'] = 'OpenAlex HTTP 429: ' . mb_substr((string) ($data['message'] ?? ''), 0, 160) . ' — dijeda sampai ' . date('Y-m-d H:i', $until);
                } else {
                    $out['error'] = 'citation batch ' . $code . ': ' . mb_substr((string) ($data['message'] ?? ''), 0, 200);
                }
                break;
            }
            $seen = [];
            foreach ((array) ($data['items'] ?? []) as $item) {
                $d = CitationStore::doi($item['doi'] ?? '');
                if ($d === '' || !isset($valid[$d])) {
                    continue;
                }
                $seen[$d] = true;
                try {
                    $item['doi'] = $valid[$d];
                    $out['links'] += $store->saveBatchItem($item);
                    $out[!empty($item['found']) ? 'found' : 'not_found']++;
                } catch (Throwable $e) {
                    error_log('[CitationTask] ' . $d . ': ' . $e->getMessage());
                }
                $out['checked']++;
            }
            foreach ($valid as $d => $orig) {
                if (!isset($seen[$d])) {
                    $store->markPublication($orig, 'invalid');
                }
            }
        }
        return $out;
    }

    /** Lanjutan pengutip (OpenAlex cursor), yang paling banyak dikutip dulu. */
    public function citing(float $budget): array
    {
        if (($until = self::pausedUntil()) !== null) {
            return self::pausedResult($until);
        }
        $rows = $this->pdo->query(
            'SELECT doi, citing_cursor, citing_openalex_id FROM publications WHERE citing_cursor IS NOT NULL
             ORDER BY citation_count DESC, doi LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return ['ran' => false];
        }
        $deadline = microtime(true) + $budget;
        $store = new CitationStore($this->pdo);
        $mod = new CitationBatchModule();
        $out = ['ran' => true, 'articles' => 0, 'links' => 0, 'completed' => 0];
        foreach ($rows as $r) {
            if (microtime(true) > $deadline - 10) {
                break;
            }
            $res = $mod->getCiting((string) $r['doi'], $r['citing_openalex_id'] ?: null, (string) $r['citing_cursor'], self::CITING_PAGES);
            $out['articles']++;
            $code = (int) ($res['code'] ?? 200);
            if (($res['status'] ?? '') === 'success') {
                $out['links'] += $store->saveCitingPage((string) $r['doi'], $res);
                if (!empty($res['complete'])) {
                    $out['completed']++;
                }
            } elseif ($code === 404 || $code === 400) {
                $store->setCursor((string) $r['doi'], null);
            } elseif ($code === 429) {
                $until = self::pause($res);
                $out['error'] = 'OpenAlex HTTP 429 — dijeda sampai ' . date('Y-m-d H:i', $until);
                break;
            } else {
                $out['error'] = 'citing ' . $code . ': ' . mb_substr((string) ($res['message'] ?? ''), 0, 200);
                break;
            }
        }
        return $out;
    }

    private static function pauseFile(): string
    {
        return dirname(__DIR__, 3) . '/writable/openalex_pause.json';
    }

    /** Jeda semua tugas OpenAlex harvester (juga dipakai AffiliationTask). */
    public static function pause(array $data): int
    {
        $secs = (int) ($data['retry_after'] ?? 0);
        $secs = $secs > 0 ? min(self::PAUSE_MAX, $secs) : self::PAUSE_DEFAULT;
        $until = time() + $secs;
        @file_put_contents(self::pauseFile(), json_encode(['until' => $until, 'at' => date('c'), 'message' => mb_substr((string) ($data['message'] ?? ''), 0, 200)]), LOCK_EX);
        return $until;
    }

    private static function pausedResult(int $until): array
    {
        return ['ran' => false, 'skipped' => 'OpenAlex menolak sementara (HTTP 429, jatah harian/batas laju habis); dilanjutkan setelah ' . date('Y-m-d H:i', $until)];
    }
}
