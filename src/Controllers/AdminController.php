<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;
use Sangia\Api\Database\Connection;
use Sangia\Gateway\ApiKeyMiddleware;

class AdminController extends BaseController
{
    private const REVOKE_FILE = __DIR__ . '/../../writable/revoked_keys.txt'; // fallback

    public function revokeKey(): void
    {
        $this->assertAdminCaller();

        $body = $this->jsonBody();
        $key  = $this->stringParam($body, 'key');

        if (empty($key)) {
            Response::json(['status' => 'error', 'message' => 'key is required'], 400);
        }

        if (!ApiKeyMiddleware::isWellFormed($key)) {
            Response::json(['status' => 'error', 'message' => 'key format is invalid'], 400);
        }

        $hash = hash('sha256', $key);

        $pdo = Connection::get();
        $savedToDb = false;
        if ($pdo !== null) {
            try {
                // Try updating existing row first. The row is created by whichever app minted
                // the key: sciecola (tools/generate-api-key.php) or sangia-scieco.
                $stmt = $pdo->prepare('UPDATE api_keys SET is_active = 0 WHERE key_hash = ?');
                $stmt->execute([$hash]);
                if ($stmt->rowCount() === 0) {
                    // Key not registered yet — insert it as revoked so isRevoked() finds it.
                    // user_id is NOT NULL in the unified schema, so it must be supplied.
                    $userId = ApiKeyMiddleware::userIdOf($key) ?? 'unknown';
                    $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
                    if ($driver === 'pgsql') {
                        $pdo->prepare('INSERT INTO api_keys (key_hash, user_id, is_active) VALUES (?, ?, 0)
                                       ON CONFLICT (key_hash) DO UPDATE SET is_active = 0')
                            ->execute([$hash, $userId]);
                    } else {
                        $pdo->prepare('INSERT INTO api_keys (key_hash, user_id, is_active) VALUES (?, ?, 0)
                                       ON DUPLICATE KEY UPDATE is_active = 0')
                            ->execute([$hash, $userId]);
                    }
                }
                $savedToDb = true;
            } catch (\Throwable $e) {
                // Tabel api_keys belum ada / DB error → simpan ke berkas cadangan di bawah.
                error_log('[AdminController] revoke via DB failed: ' . $e->getMessage());
            }
        }

        if (!$savedToDb) {
            // No DB (or DB error) — write sha256 hash to file (read back by ApiKeyMiddleware)
            @mkdir(dirname(self::REVOKE_FILE), 0755, true);
            if (file_put_contents(self::REVOKE_FILE, $hash . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
                Response::json(['status' => 'error', 'code' => 500, 'message' => 'Could not persist revocation'], 500);
            }
        }

        Response::json(['status' => 'success', 'message' => 'Key revoked']);
    }

    private function assertAdminCaller(): void
    {
        $callerUserId = ApiKeyMiddleware::getUserId();
        $allowedUsers = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($_ENV['SANGIA_ADMIN_USER_IDS'] ?? getenv('SANGIA_ADMIN_USER_IDS') ?: ''))
        )));

        if ($callerUserId === null || empty($allowedUsers) || !in_array($callerUserId, $allowedUsers, true)) {
            Response::json([
                'status'  => 'error',
                'code'    => 403,
                'message' => 'Forbidden. Admin credentials required.'
            ], 403);
        }
    }
}
