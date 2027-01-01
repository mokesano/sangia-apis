<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Config\Config;
use Sangia\Api\Database\Connection;
use Sangia\Api\Harvest\Harvester;
use Sangia\Api\Harvest\HarvestQueue;
use Sangia\Api\Harvest\HarvestSchema;
use Sangia\Api\Response;
use Sangia\Gateway\ApiKeyMiddleware;

/**
 * Endpoint harvester.
 *
 *   GET|POST /api/v1/harvest/tick     pemicu prioritas 2 (cron-job.org / UptimeRobot) dan prioritas 3
 *                                     (cron aplikasi Sciecola). Publik, tetapi wajib header
 *                                     X-Harvest-Key = HARVEST_TICK_SECRET (nama & nilai sama di .env
 *                                     sangia-apis dan Sciecola). Kunci di URL/query ditolak.
 *                                     Header opsional: X-Harvest-Trigger: sciecola (bawaan external),
 *                                     X-Harvest-Task: queue|citations|… (satu tugas, tidak ditunda).
 *                                     Respons 202 dikirim lebih dulu, lalu putaran dikerjakan
 *                                     (HARVEST_HTTP_BUDGET detik, bawaan 50).
 *   POST     /api/v1/harvest/run      cadangan bila Sciecola belum punya HARVEST_TICK_SECRET: memakai
 *                                     SANGIA_API_KEY (hanya key layanan/admin) — dicatat sebagai
 *                                     pemicu "sciecola". Body opsional {"task": "citations"|…}.
 *   POST     /api/v1/harvest/jobs     menambah pekerjaan (API key; pengguna Sciecola & eksternal):
 *                                     {type: "orcid"|"scopus_author", identifier, priority 0–5,
 *                                      sdg_version: "v1"…"v5" (bawaan v5)}
 *   GET      /api/v1/harvest/jobs/{id} status pekerjaan milik pemegang API key
 *   GET      /api/v1/harvest/status   ringkasan antrean + putaran terakhir (API key)
 */
class HarvestController extends BaseController
{
    /** Batas pekerjaan aktif per pemegang API key (mencegah antrean dibanjiri). */
    private const MAX_ACTIVE_PER_KEY = 100;

    public function tick(): void
    {
        $secret = (string) Config::get('HARVEST_TICK_SECRET', '');
        if (strlen($secret) < 32) {
            Response::error('Harvest tick is not configured (HARVEST_TICK_SECRET, at least 32 characters)', 503);
        }
        if (isset($_GET['key']) || isset($_GET['secret']) || isset($_GET['harvest_key'])) {
            Response::error('Send the key in the X-Harvest-Key header, not in the URL', 400);
        }
        $given = (string) ($_SERVER['HTTP_X_HARVEST_KEY'] ?? '');
        if ($given === '' || !hash_equals($secret, $given)) {
            Response::error('Invalid or missing X-Harvest-Key', 401);
        }

        $trigger = strtolower(trim((string) ($_SERVER['HTTP_X_HARVEST_TRIGGER'] ?? ''))) === 'sciecola' ? 'sciecola' : 'external';
        $task = trim((string) ($_SERVER['HTTP_X_HARVEST_TASK'] ?? ''));
        if ($task !== '' && $task !== 'queue' && !in_array($task, Harvester::ALL_TASKS, true)) {
            Response::error('Unknown task: ' . $task, 400);
        }
        // Tolak lebih awal (tanpa 202) bila pemicu berprioritas lebih tinggi sedang aktif
        if ($task === '' && ($reason = Harvester::shouldDefer($trigger)) !== null) {
            Response::json(['status' => 'deferred', 'trigger' => $trigger, 'reason' => $reason]);
        }
        $this->respondThenRun($trigger, $task !== '' ? $task : null);
    }

    /** Jawab 202 seketika, lalu kerjakan satu putaran (HARVEST_HTTP_BUDGET detik). */
    private function respondThenRun(string $trigger, ?string $only): void
    {
        $budget = max(15.0, min(280.0, (float) Config::get('HARVEST_HTTP_BUDGET', '50')));
        $body = json_encode(['status' => 'accepted', 'budget_seconds' => $budget, 'task' => $only, 'time' => date('c')]);
        ignore_user_abort(true);
        @set_time_limit((int) $budget + 30);
        http_response_code(202);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Content-Length: ' . strlen((string) $body));
        header('Connection: close');
        echo $body;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level()) ob_end_flush();
            flush();
        }
        Harvester::tick($trigger, $budget, $only);
        exit;
    }

    public function run(): void
    {
        $user = (string) ApiKeyMiddleware::getUserId();
        $allowed = array_filter(array_map('trim', array_merge(
            explode(',', (string) Config::get('RATE_LIMIT_SERVICE_USER_IDS', 'sciecola')),
            explode(',', (string) Config::get('SANGIA_ADMIN_USER_IDS', ''))
        )));
        if ($user === '' || !in_array($user, $allowed, true)) {
            Response::error('This API key may not trigger the harvester', 403);
        }
        $body = $this->jsonBody();
        $task = $this->stringParam($body, 'task');
        if ($task !== '' && $task !== 'queue' && !in_array($task, Harvester::ALL_TASKS, true)) {
            Response::error('Unknown task: ' . $task, 400);
        }
        if ($task === '' && ($reason = Harvester::shouldDefer('sciecola')) !== null) {
            Response::json(['status' => 'deferred', 'trigger' => 'sciecola', 'reason' => $reason]);
        }
        $this->respondThenRun('sciecola', $task !== '' ? $task : null);
    }

    public function enqueue(): void
    {
        $pdo = $this->pdo();
        $body = $this->jsonBody();
        $type = strtolower($this->stringParam($body, 'type', 'orcid'));
        $id   = $this->stringParam($body, 'identifier');
        if ($id === '') {
            Response::error('identifier is required', 400);
        }
        $user = ApiKeyMiddleware::getUserId();
        $st = $pdo->prepare('SELECT COUNT(*) FROM ' . HarvestSchema::JOBS . " WHERE requested_by = ? AND status IN ('pending', 'running')");
        $st->execute([$user]);
        if ((int) $st->fetchColumn() >= self::MAX_ACTIVE_PER_KEY) {
            Response::error('Too many active harvest jobs for this API key (max ' . self::MAX_ACTIVE_PER_KEY . ')', 429);
        }
        // Prioritas dari pemohon dibatasi 0–5; 6–10 dicadangkan untuk Sciecola (profil yang sedang dibuka).
        $priority = max(0, min(5, (int) ($body['priority'] ?? 3)));
        $sdgVersion = strtolower($this->stringParam($body, 'sdg_version', 'v5'));
        if (!in_array($sdgVersion, \Sangia\Api\Harvest\SdgSettings::API_VERSIONS, true)) {
            Response::error('sdg_version must be one of ' . implode(', ', \Sangia\Api\Harvest\SdgSettings::API_VERSIONS), 400);
        }
        try {
            $r = (new HarvestQueue($pdo))->enqueue($type, $id, $priority, 'api', $user, ['sdg_version' => $sdgVersion]);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        }
        Response::json(['status' => 'success', 'job_id' => $r['id'], 'duplicate' => $r['duplicate']], $r['duplicate'] ? 200 : 201);
    }

    public function job(int $id): void
    {
        $job = (new HarvestQueue($this->pdo()))->get($id);
        if ($job === null || (string) ($job['requested_by'] ?? '') !== (string) ApiKeyMiddleware::getUserId()) {
            Response::notFound('Harvest job not found');
        }
        unset($job['progress']['stubs'], $job['progress_json'], $job['result_json'], $job['locked_by']);
        Response::json(['status' => 'success', 'data' => $job]);
    }

    public function status(): void
    {
        Response::json(['status' => 'success', 'data' => Harvester::status($this->pdo())]);
    }

    private function pdo(): \PDO
    {
        $pdo = Connection::get();
        if ($pdo === null) {
            Response::error('Database unavailable', 503);
        }
        HarvestSchema::ensure($pdo);
        return $pdo;
    }
}
