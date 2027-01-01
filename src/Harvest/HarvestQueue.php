<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;

/**
 * Antrean perayapan di tabel harvest_jobs (database bersama).
 *
 * Status: pending → running → completed | failed. Pekerjaan yang gagal dicoba lagi sampai
 * MAX_ATTEMPTS dengan jeda bertambah (run_after). Pekerjaan "running" yang lease-nya
 * (locked_until) lewat dianggap terhenti dan boleh diambil pekerja lain, dengan progress_json
 * sebagai titik lanjut — jadi putaran yang terputus (batas waktu PHP, server restart) tidak
 * mengulang dari awal.
 *
 * Klaim atomik tanpa fitur khusus basis data: UPDATE … WHERE id = ? AND (status = 'pending' OR
 * lease lewat); hanya pekerja yang rowCount() = 1 yang memegang pekerjaan itu.
 */
final class HarvestQueue
{
    public const MAX_ATTEMPTS = 3;
    /** Lama lease satu klaim (detik); diperpanjang setiap kali progres disimpan. */
    public const LEASE = 600;

    /** Jenis pekerjaan antrean: orcid (ORCID iD) dan scopus_author (Scopus Author ID). */
    public const TYPES = ['orcid', 'scopus_author'];

    public function __construct(private PDO $pdo)
    {
        HarvestSchema::ensure($pdo);
    }

    public static function now(int $offset = 0): string
    {
        return date('Y-m-d H:i:s', time() + $offset);
    }

    /**
     * Menambah pekerjaan, kecuali sudah ada yang pending/running untuk identifier yang sama;
     * bila prioritas baru lebih tinggi, prioritas pekerjaan yang ada dinaikkan.
     * @return array{id:int,duplicate:bool}
     */
    public function enqueue(string $type, string $identifier, int $priority = 5, string $source = 'sciecola', ?string $requestedBy = null, array $options = []): array
    {
        $type = strtolower(trim($type));
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Jenis pekerjaan tidak dikenal: ' . $type);
        }
        $identifier = self::normalizeIdentifier($type, $identifier);
        $priority   = max(0, min(10, $priority));

        $st = $this->pdo->prepare('SELECT id, priority FROM ' . HarvestSchema::JOBS . "
            WHERE job_type = ? AND identifier = ? AND status IN ('pending', 'running') ORDER BY id LIMIT 1");
        $st->execute([$type, $identifier]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if ($priority > (int) $row['priority']) {
                $this->pdo->prepare('UPDATE ' . HarvestSchema::JOBS . ' SET priority = ?, updated_at = ? WHERE id = ?')
                    ->execute([$priority, self::now(), (int) $row['id']]);
            }
            return ['id' => (int) $row['id'], 'duplicate' => true];
        }

        // opsi awal (mode "full", sdg_version pilihan pengguna API) disimpan di progress_json
        $options = array_intersect_key($options, ['mode' => 1, 'sdg_version' => 1]);
        $this->pdo->prepare('INSERT INTO ' . HarvestSchema::JOBS . '
            (job_type, identifier, priority, status, attempts, source, requested_by, progress_json, created_at, updated_at)
            VALUES (?, ?, ?, \'pending\', 0, ?, ?, ?, ?, ?)')
            ->execute([$type, $identifier, $priority, mb_substr($source, 0, 40), $requestedBy !== null ? mb_substr($requestedBy, 0, 100) : null,
                $options !== [] ? self::json($options) : null, self::now(), self::now()]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'duplicate' => false];
    }

    public static function normalizeIdentifier(string $type, string $identifier): string
    {
        $identifier = trim($identifier);
        if ($type === 'orcid') {
            if (preg_match('/(\d{4}-\d{4}-\d{4}-\d{3}[\dX])/i', $identifier, $m)) {
                $identifier = strtoupper($m[1]);
            }
            if (!self::validOrcid($identifier)) {
                throw new \InvalidArgumentException('ORCID tidak valid: ' . $identifier);
            }
        } elseif ($type === 'scopus_author' && !preg_match('/^\d{5,15}$/', $identifier)) {
            throw new \InvalidArgumentException('Scopus Author ID tidak valid (hanya angka): ' . $identifier);
        }
        return mb_substr($identifier, 0, 255);
    }

    /** Format + checksum ISO 7064 11,2 (sama dengan Sciecola\Support\Orcid::valid). */
    public static function validOrcid(string $orcid): bool
    {
        if (!preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $orcid)) {
            return false;
        }
        $digits = str_replace('-', '', $orcid);
        $total = 0;
        for ($i = 0; $i < 15; $i++) {
            $total = ($total + (int) $digits[$i]) * 2;
        }
        $check = (12 - ($total % 11)) % 11;
        return $digits[15] === ($check === 10 ? 'X' : (string) $check);
    }

    /**
     * Mengambil satu pekerjaan untuk $worker: prioritas tertinggi lalu terlama.
     * @return array<string,mixed>|null baris pekerjaan (progress sudah diurai) atau null
     */
    public function claim(string $worker): ?array
    {
        $now = self::now();
        $st = $this->pdo->prepare('SELECT id FROM ' . HarvestSchema::JOBS . "
            WHERE (status = 'pending' AND (run_after IS NULL OR run_after <= ?))
               OR (status = 'running' AND locked_until < ?)
            ORDER BY priority DESC, id LIMIT 10");
        $st->execute([$now, $now]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $up = $this->pdo->prepare('UPDATE ' . HarvestSchema::JOBS . "
                SET status = 'running', locked_by = ?, locked_until = ?, updated_at = ?, started_at = COALESCE(started_at, ?)
                WHERE id = ? AND ((status = 'pending' AND (run_after IS NULL OR run_after <= ?)) OR (status = 'running' AND locked_until < ?))");
            $up->execute([$worker, self::now(self::LEASE), $now, $now, (int) $id, $now, $now]);
            if ($up->rowCount() === 1) {
                return $this->get((int) $id);
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . HarvestSchema::JOBS . ' WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['progress'] = json_decode((string) ($row['progress_json'] ?? ''), true) ?: [];
        $row['result']   = json_decode((string) ($row['result_json'] ?? ''), true) ?: [];
        return $row;
    }

    /** Menyimpan progres dan memperpanjang lease (dipanggil di antara batch). */
    public function saveProgress(array $job, string $worker): void
    {
        $this->pdo->prepare('UPDATE ' . HarvestSchema::JOBS . '
            SET progress_json = ?, result_json = ?, locked_until = ?, updated_at = ? WHERE id = ? AND locked_by = ?')
            ->execute([self::json($job['progress'] ?? []), self::json($job['result'] ?? []), self::now(self::LEASE), self::now(), (int) $job['id'], $worker]);
    }

    /** Pekerjaan berhenti karena waktu putaran habis: kembali pending, progres tetap. */
    public function yield(array $job, string $worker): void
    {
        $this->pdo->prepare('UPDATE ' . HarvestSchema::JOBS . "
            SET status = 'pending', progress_json = ?, result_json = ?, locked_by = NULL, locked_until = NULL, updated_at = ?
            WHERE id = ? AND locked_by = ?")
            ->execute([self::json($job['progress'] ?? []), self::json($job['result'] ?? []), self::now(), (int) $job['id'], $worker]);
    }

    public function complete(array $job, string $worker): void
    {
        $this->pdo->prepare('UPDATE ' . HarvestSchema::JOBS . "
            SET status = 'completed', progress_json = ?, result_json = ?, error = NULL, locked_by = NULL, locked_until = NULL,
                updated_at = ?, finished_at = ? WHERE id = ? AND locked_by = ?")
            ->execute([self::json($job['progress'] ?? []), self::json($job['result'] ?? []), self::now(), self::now(), (int) $job['id'], $worker]);
    }

    /** Gagal: dicoba lagi (jeda 5 menit × percobaan) sampai MAX_ATTEMPTS, lalu failed. */
    public function fail(array $job, string $worker, string $error): void
    {
        $attempts = (int) ($job['attempts'] ?? 0) + 1;
        $final    = $attempts >= self::MAX_ATTEMPTS;
        $this->pdo->prepare('UPDATE ' . HarvestSchema::JOBS . '
            SET status = ?, attempts = ?, error = ?, progress_json = ?, result_json = ?, locked_by = NULL, locked_until = NULL,
                run_after = ?, updated_at = ?, finished_at = ? WHERE id = ? AND locked_by = ?')
            ->execute([
                $final ? 'failed' : 'pending', $attempts, mb_substr($error, 0, 500),
                self::json($job['progress'] ?? []), self::json($job['result'] ?? []),
                $final ? null : self::now(300 * $attempts), self::now(), $final ? self::now() : null,
                (int) $job['id'], $worker,
            ]);
    }

    /** @return array{pending:int,running:int,completed:int,failed:int} */
    public function counts(): array
    {
        $c = ['pending' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0];
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n FROM ' . HarvestSchema::JOBS . ' GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($c[$r['status']])) {
                $c[$r['status']] = (int) $r['n'];
            }
        }
        return $c;
    }

    private static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
