<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Sangia\Api\Config\Config;
use Sangia\Api\Database\Connection;
use Sangia\Api\Harvest\Tasks\AffiliationTask;
use Sangia\Api\Harvest\Tasks\CitationTask;
use Sangia\Api\Harvest\Tasks\ExpandTask;
use Sangia\Api\Harvest\Tasks\IssnTask;
use Sangia\Api\Harvest\Tasks\JournalTask;
use Sangia\Api\Harvest\Tasks\ResearcherTask;
use Sangia\Api\Harvest\Tasks\RorTask;
use Throwable;

/**
 * Harvester sangia-apis: satu putaran mengerjakan SEMUA perayapan dan langsung menyimpan hasilnya
 * ke database bersama. Tidak bergantung pada Sciecola (Sciecola hanya mencatat permintaan di
 * harvest_jobs dan memantau harvest_runs).
 *
 * Isi satu putaran:
 *   1. Penjadwalan: penyegaran ORCID (HARVEST_REFRESH_DAYS, bawaan 30) dan Scopus Author ID
 *      peneliti ber-scopus_id (HARVEST_SCOPUS_REFRESH_DAYS, bawaan 30) masuk antrean.
 *   2. Antrean harvest_jobs (orcid, scopus_author), prioritas tertinggi dulu — paling lama
 *      QUEUE_SHARE dari waktu putaran; sisa waktu setelah tugas pengayaan kembali ke antrean.
 *   3. Tugas pengayaan bergiliran (dahulu cron aplikasi Sciecola), bergantian sampai waktu habis;
 *      tugas tanpa pekerjaan dilewati:
 *        citations   jumlah kutipan, referensi, pengutip pertama tiap artikel (OpenAlex + Crossref)
 *        citing      lanjutan pengutip sampai lengkap
 *        expand      karya pengutip/rujukan yang belum ada → artikel baru (+ SDG, + penemuan ORCID)
 *        journals    metrik Scopus & SINTA jurnal
 *        issn        ISSN jurnal dari Crossref
 *        researchers profil Scopus/SINTA peneliti
 *        affiliations afiliasi setiap penulis dari artikel (OpenAlex + Crossref); afiliasi tampilan
 *                    peneliti = afiliasi pada artikel terbitan paling baru, bukan dari ORCID
 *        ror         sinkronisasi institusi dengan ROR (nama kanonik, alias, gabung duplikat)
 *      ORCID rekan penulis yang ditemukan saat karya diproses masuk antrean (Discovery).
 *
 * Tiga tingkat prioritas pemicu (semuanya memanggil tick(); shouldDefer() menegakkan urutannya):
 *   1 cli       Cron Jobs cPanel: php bin/harvest.php (tiap 5 menit) — selalu dikerjakan.
 *   2 external  cron-job.org / UptimeRobot memanggil GET|POST /api/v1/harvest/tick tiap 5 menit
 *               dengan header X-Harvest-Key = HARVEST_TICK_SECRET — dilewati bila prioritas 1
 *               berjalan dalam CLI_WINDOW detik terakhir.
 *   3 sciecola  cron aplikasi Sciecola (bergantung pada pengunjung) memanggil URL yang sama dengan
 *               HARVEST_TICK_SECRET + X-Harvest-Trigger: sciecola — dilewati bila prioritas 1
 *               atau 2 berjalan dalam STANDBY_WINDOW detik terakhir.
 *   Permintaan admin untuk satu tugas ("Jalankan" di Sciecola) tidak ditunda.
 *
 * Satu putaran pada satu waktu (kunci berkas writable/harvest.lock). Setiap putaran dicatat di
 * harvest_runs; summary_json memuat hasil tiap pekerjaan dan tiap tugas.
 */
final class Harvester
{
    public const REFRESH_PER_TICK = 10;
    /** Prioritas 2 menunggu bila prioritas 1 (cron server) berjalan dalam rentang ini (detik). */
    public const CLI_WINDOW = 420;
    /** Prioritas 3 menunggu bila prioritas 1 atau 2 berjalan dalam rentang ini (detik). */
    public const STANDBY_WINDOW = 900;
    public const KEEP_RUNS = 5000;
    /** Bagian waktu putaran untuk antrean sebelum tugas pengayaan. */
    private const QUEUE_SHARE = 0.6;

    /** Urutan giliran tugas pengayaan; kutipan mendapat giliran terbanyak (pekerjaan terbanyak). */
    public const TASKS = ['citations', 'citing', 'affiliations', 'expand', 'journals', 'citations', 'ror', 'issn', 'expand', 'citing', 'affiliations', 'citations', 'researchers'];
    /** Semua tugas pengayaan (untuk pemantauan & "Jalankan" per tugas dari Sciecola). */
    public const ALL_TASKS = ['citations', 'citing', 'expand', 'journals', 'issn', 'researchers', 'affiliations', 'ror'];
    /** Batas waktu satu tugas per giliran (detik). */
    private const TASK_MAX = ['citations' => 90, 'citing' => 60, 'expand' => 60, 'journals' => 40, 'issn' => 25, 'researchers' => 40, 'affiliations' => 60, 'ror' => 40];

    /**
     * @param string|null $only 'queue' = antrean saja; nama tugas = tugas itu saja; null = semuanya
     */
    public static function tick(string $trigger, float $budget, ?string $only = null): array
    {
        // Urutan prioritas: putaran penuh dari pemicu yang lebih rendah ditunda bila pemicu yang
        // lebih tinggi sedang aktif. Tidak dicatat di harvest_runs (bukan putaran).
        if ($only === null && ($reason = self::shouldDefer($trigger)) !== null) {
            return ['ran' => false, 'deferred' => true, 'reason' => $reason];
        }
        $lock = self::lock();
        if ($lock === null) {
            return ['ran' => false, 'busy' => true];
        }
        $t0 = microtime(true);
        $budget = max(10.0, $budget);
        $deadline = $t0 + $budget;
        try {
            $pdo = Connection::get();
            if ($pdo === null) {
                return ['ran' => false, 'error' => 'Database tidak terhubung (DB_* di .env sangia-apis)'];
            }
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            HarvestSchema::ensure($pdo);
            AffiliationSchema::safe($pdo);
            $queue  = new HarvestQueue($pdo);
            $runId  = self::startRun($pdo, $trigger);
            $worker = substr((gethostname() ?: 'host') . '-' . getmypid() . '-' . bin2hex(random_bytes(3)), 0, 64);
            $store  = new ResearchStore($pdo);
            $sdg    = new SdgSettings($pdo);
            Discovery::reset();
            ExpandTask::reset();
            RorTask::reset();
            $msg = null;

            $scheduled = ['refresh' => 0, 'scopus' => 0];
            if ($only === null || $only === 'queue') {
                try {
                    $scheduled['refresh'] = self::scheduleRefresh($pdo, $queue);
                    $scheduled['scopus']  = self::scheduleScopus($pdo, $queue);
                } catch (Throwable $e) {
                    error_log('[Harvester] schedule: ' . $e->getMessage());
                }
            }

            $done = [];
            if ($only === null || $only === 'queue') {
                $until = $only === 'queue' ? $deadline : $t0 + $budget * self::QUEUE_SHARE;
                self::drain($pdo, $queue, $store, $sdg, $worker, min($until, $deadline), $deadline, $done, $msg);
            }

            $tasks = [];
            if ($only === null || in_array($only, self::ALL_TASKS, true)) {
                $tasks = self::runTasks($pdo, $store, $sdg, $queue, $deadline, $only);
                foreach ($tasks as $r) {
                    if (!empty($r['error'])) {
                        $msg ??= mb_substr((string) $r['error'], 0, 300);
                    }
                }
            }

            if ($only === null) {
                self::drain($pdo, $queue, $store, $sdg, $worker, $deadline, $deadline, $done, $msg);
            }

            $counts = $queue->counts();
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $summary = ['jobs' => $done, 'tasks' => $tasks, 'counts' => $counts,
                'refresh_enqueued' => $scheduled['refresh'], 'scopus_enqueued' => $scheduled['scopus'], 'discovered' => Discovery::used()];
            self::finishRun($pdo, $runId, $ms, $summary, $msg);
            return ['ran' => true, 'run_id' => $runId, 'ms' => $ms] + $summary;
        } catch (Throwable $e) {
            error_log('[Harvester] ' . $e->getMessage());
            return ['ran' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Alasan menunda pemicu $trigger, atau null bila boleh berjalan. */
    public static function shouldDefer(string $trigger): ?string
    {
        if ($trigger === 'cli') {
            return null; // prioritas 1 selalu dikerjakan
        }
        try {
            $pdo = Connection::get();
            if ($pdo === null) {
                return null;
            }
            HarvestSchema::ensure($pdo);
            $higher = $trigger === 'external' ? ['cli'] : ['cli', 'external'];
            $window = $trigger === 'external' ? self::CLI_WINDOW : self::STANDBY_WINDOW;
            $st = $pdo->prepare('SELECT trigger_by, MAX(started_at) AS at FROM ' . HarvestSchema::RUNS
                . ' WHERE trigger_by IN (' . implode(',', array_fill(0, count($higher), '?')) . ') AND started_at > ? GROUP BY trigger_by');
            $st->execute(array_merge($higher, [HarvestQueue::now(-$window)]));
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ? 'pemicu prioritas lebih tinggi (' . $row['trigger_by'] . ') aktif sejak ' . $row['at'] : null;
        } catch (Throwable $e) {
            error_log('[Harvester] defer: ' . $e->getMessage());
            return null;
        }
    }

    /** Mengerjakan antrean sampai $until (pekerjaan yang sedang jalan boleh sampai $deadline). */
    private static function drain(PDO $pdo, HarvestQueue $queue, ResearchStore $store, SdgSettings $sdg, string $worker, float $until, float $deadline, array &$done, ?string &$msg): void
    {
        while (microtime(true) < min($until, $deadline - 8)) {
            $job = $queue->claim($worker);
            if ($job === null) {
                return;
            }
            $done[] = self::runJob($pdo, $queue, $store, $sdg, $job, $worker, min($deadline, max($until, microtime(true) + 20)), $msg);
        }
    }

    private static function runJob(PDO $pdo, HarvestQueue $queue, ResearchStore $store, SdgSettings $sdg, array $job, string $worker, float $deadline, ?string &$msg): array
    {
        $jt = microtime(true);
        $before = (int) ($job['progress']['offset'] ?? 0);
        $checkpoint = static fn (array $j) => $queue->saveProgress($j, $worker);
        try {
            $finished = match ($job['job_type']) {
                'orcid'         => (new OrcidWorker($pdo, $store, $sdg, $queue))->advance($job, $deadline, $checkpoint),
                'scopus_author' => (new ScopusWorker($pdo, $store, $sdg, $queue))->advance($job, $deadline, $checkpoint),
                default         => throw new \RuntimeException('Jenis pekerjaan tidak didukung: ' . $job['job_type']),
            };
            $finished ? $queue->complete($job, $worker) : $queue->yield($job, $worker);
            $status = $finished ? 'completed' : 'running';
            $error  = null;
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 300);
            $queue->fail($job, $worker, $error);
            $status = (int) $job['attempts'] + 1 >= HarvestQueue::MAX_ATTEMPTS ? 'failed' : 'retry';
            $msg ??= $error;
            error_log('[Harvester] job ' . $job['id'] . ': ' . $e->getMessage());
        }
        return [
            'id'         => (int) $job['id'],
            'type'       => $job['job_type'],
            'identifier' => $job['identifier'],
            'source'     => $job['source'] ?? null,
            'status'     => $status,
            'offset'     => (int) ($job['progress']['offset'] ?? 0),
            'total'      => (int) ($job['progress']['total'] ?? 0),
            'advanced'   => max(0, (int) ($job['progress']['offset'] ?? 0) - $before),
            'result'     => $job['result'] ?? [],
            'error'      => $error,
            'ms'         => (int) round((microtime(true) - $jt) * 1000),
        ];
    }

    /**
     * Tugas pengayaan bergiliran sampai $deadline (atau satu tugas bila $only). Giliran berikutnya
     * disimpan di writable/harvest_state.json.
     * @return array<string,array> hasil per tugas (gabungan bila satu tugas jalan lebih dari sekali)
     */
    private static function runTasks(PDO $pdo, ResearchStore $store, SdgSettings $sdg, HarvestQueue $queue, float $deadline, ?string $only): array
    {
        $list = $only !== null ? [$only] : self::TASKS;
        $i = $only !== null ? 0 : (int) (self::state()['next'] ?? 0) % count($list);
        $distinct = count(array_unique($list));
        $out = [];
        $idle = [];
        $n = 0;
        for (; $n < count($list) * 3; $n++) {
            $task = $list[($i + $n) % count($list)];
            $left = $deadline - microtime(true);
            if ($left < 12 || count($idle) >= $distinct) {
                break;
            }
            if (isset($idle[$task])) {
                continue;
            }
            $t = microtime(true);
            try {
                $r = self::runTask($task, $pdo, $store, $sdg, $queue, min((float) self::TASK_MAX[$task], $left - 5));
            } catch (Throwable $e) {
                $r = ['ran' => true, 'error' => mb_substr($e->getMessage(), 0, 300)];
                error_log('[Harvester] task ' . $task . ': ' . $e->getMessage());
            }
            $r['ms'] = (int) round((microtime(true) - $t) * 1000);
            $out[$task] = isset($out[$task]) ? self::mergeResult($out[$task], $r) : $r;
            if (empty($r['ran']) || !empty($r['error'])) {
                $idle[$task] = true; // tanpa pekerjaan / layanan gagal: tidak diulang di putaran ini
            }
            if ($only !== null) {
                break;
            }
        }
        if ($only === null) {
            self::saveState(['next' => ($i + $n) % count($list), 'at' => date('c')]);
        }
        return $out;
    }

    private static function runTask(string $task, PDO $pdo, ResearchStore $store, SdgSettings $sdg, HarvestQueue $queue, float $budget): array
    {
        return match ($task) {
            'citations'   => (new CitationTask($pdo))->citations($budget),
            'citing'      => (new CitationTask($pdo))->citing($budget),
            'expand'      => (new ExpandTask($pdo, $store, $sdg, $queue))->step($budget),
            'journals'    => (new JournalTask($pdo))->step($budget),
            'issn'        => (static function () use ($pdo, $budget): array {
                $res = new IssnTask($pdo);
                return $res->pendingCount() === 0 ? ['ran' => false] : ['ran' => true] + $res->fill(10, $budget);
            })(),
            'researchers' => ResearcherTask::step($pdo, $budget),
            'affiliations' => (new AffiliationTask($pdo))->step($budget),
            'ror'         => (new RorTask($pdo))->step($budget),
        };
    }

    /** Dua giliran tugas yang sama dalam satu putaran: angka dijumlah, sisanya nilai terakhir. */
    private static function mergeResult(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if ($k === 'ran') {
                $a[$k] = !empty($a[$k]) || !empty($v);
            } elseif (is_int($v) && is_int($a[$k] ?? null)) {
                $a[$k] += $v;
            } elseif (is_array($v) && is_array($a[$k] ?? null)) {
                $a[$k] = self::mergeResult($a[$k], $v);
            } else {
                $a[$k] = $v;
            }
        }
        return $a;
    }

    private static function state(): array
    {
        $j = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/writable/harvest_state.json'), true);
        return is_array($j) ? $j : [];
    }

    private static function saveState(array $s): void
    {
        @file_put_contents(dirname(__DIR__, 2) . '/writable/harvest_state.json', json_encode($s), LOCK_EX);
    }

    /** @return resource|null */
    private static function lock()
    {
        $dir = dirname(__DIR__, 2) . '/writable';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $fh = @fopen($dir . '/harvest.lock', 'c');
        if ($fh === false) {
            return null;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return null;
        }
        return $fh;
    }

    /**
     * Peneliti yang profilnya lebih tua dari HARVEST_REFRESH_DAYS dan belum dirayapi dalam rentang
     * itu (berhasil atau gagal) masuk antrean ORCID — karya baru di ORCID terus masuk.
     */
    private static function scheduleRefresh(PDO $pdo, HarvestQueue $queue): int
    {
        $days = max(8, (int) Config::get('HARVEST_REFRESH_DAYS', '30'));
        $stale = HarvestQueue::now(-($days - 7) * 86400); // cache_expires_at = waktu simpan + 7 hari
        $since = HarvestQueue::now(-$days * 86400);
        $st = $pdo->prepare('SELECT r.orcid FROM researchers r
            WHERE r.profile_cache_json IS NOT NULL AND (r.cache_expires_at IS NULL OR r.cache_expires_at < ?)
              AND NOT EXISTS (SELECT 1 FROM ' . HarvestSchema::JOBS . " j
                  WHERE j.job_type = 'orcid' AND j.identifier = r.orcid
                    AND (j.status IN ('pending', 'running') OR j.updated_at > ?))
            ORDER BY r.cache_expires_at LIMIT " . self::REFRESH_PER_TICK);
        $st->execute([$stale, $since]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $orcid) {
            if (HarvestQueue::validOrcid((string) $orcid) && !$queue->enqueue('orcid', (string) $orcid, 1, 'refresh')['duplicate']) {
                $n++;
            }
        }
        return $n;
    }

    /** Peneliti ber-scopus_id yang karya Scopus-nya belum dirayapi dalam HARVEST_SCOPUS_REFRESH_DAYS. */
    private static function scheduleScopus(PDO $pdo, HarvestQueue $queue): int
    {
        if ((string) (Config::get('SCOPUS_API_KEY', '') ?: (getenv('SCOPUS_API_KEY') ?: '')) === '') {
            return 0; // tanpa kunci Scopus tidak ada yang bisa dirayapi
        }
        $days = max(1, (int) Config::get('HARVEST_SCOPUS_REFRESH_DAYS', '30'));
        $st = $pdo->prepare("SELECT DISTINCT r.scopus_id FROM researchers r
            WHERE r.scopus_id IS NOT NULL AND r.scopus_id <> ''
              AND NOT EXISTS (SELECT 1 FROM " . HarvestSchema::JOBS . " j
                  WHERE j.job_type = 'scopus_author' AND j.identifier = r.scopus_id
                    AND (j.status IN ('pending', 'running') OR j.updated_at > ?))
            LIMIT " . self::REFRESH_PER_TICK);
        $st->execute([HarvestQueue::now(-$days * 86400)]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            try {
                if (!$queue->enqueue('scopus_author', (string) $sid, 1, 'refresh')['duplicate']) {
                    $n++;
                }
            } catch (\InvalidArgumentException) {
            }
        }
        return $n;
    }

    private static function startRun(PDO $pdo, string $trigger): int
    {
        $pdo->prepare('INSERT INTO ' . HarvestSchema::RUNS . ' (trigger_by, started_at, duration_ms, jobs) VALUES (?, ?, 0, 0)')
            ->execute([mb_substr($trigger, 0, 20), HarvestQueue::now()]);
        return (int) $pdo->lastInsertId();
    }

    private static function finishRun(PDO $pdo, int $runId, int $ms, array $summary, ?string $msg): void
    {
        $pdo->prepare('UPDATE ' . HarvestSchema::RUNS . ' SET finished_at = ?, duration_ms = ?, jobs = ?, summary_json = ?, message = ? WHERE id = ?')
            ->execute([HarvestQueue::now(), $ms, count($summary['jobs']), json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $msg !== null ? mb_substr($msg, 0, 500) : null, $runId]);
        if ($runId > self::KEEP_RUNS && $runId % 100 === 0) {
            $pdo->prepare('DELETE FROM ' . HarvestSchema::RUNS . ' WHERE id <= ?')->execute([$runId - self::KEEP_RUNS]);
        }
    }

    /** Ringkasan untuk GET /api/v1/harvest/status. */
    public static function status(PDO $pdo): array
    {
        HarvestSchema::ensure($pdo);
        $last = $pdo->query('SELECT id, trigger_by, started_at, finished_at, duration_ms, jobs, message FROM ' . HarvestSchema::RUNS . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
        return ['counts' => (new HarvestQueue($pdo))->counts(), 'last_run' => $last, 'tasks' => self::ALL_TASKS];
    }
}
