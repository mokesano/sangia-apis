<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Throwable;

/**
 * Tabel milik harvester sangia-apis di database bersama (sangia_ecosystem):
 *
 *   harvest_jobs  antrean perayapan (ORCID, dst.). Diisi Sciecola (profil yang dibuka, admin),
 *                 pengguna API eksternal (POST /api/v1/harvest/jobs), dan harvester sendiri
 *                 (penyegaran berkala). Dikerjakan HANYA oleh sangia-apis (Harvester::tick).
 *   harvest_runs  riwayat setiap putaran harvester (pemicu, lama, hasil) — dibaca halaman
 *                 Admin → Cron Aplikasi di Sciecola untuk pemantauan.
 *
 *   harvest_seen_dois  DOI pengutip/rujukan yang sudah dicoba dijadikan artikel (ExpandTask).
 *
 * Dibuat otomatis sekali (penanda writable/.harvest_schema_<VERSION>); MySQL/MariaDB & PostgreSQL.
 * Tabel data penelitian (researchers, publications, publication_authors, work_sdgs, journals,
 * institutions) tetap mengikuti skema Sciecola (db/schema.sql) dan TIDAK dibuat di sini.
 */
final class HarvestSchema
{
    public const VERSION = 'v2';
    public const JOBS    = 'harvest_jobs';
    public const RUNS    = 'harvest_runs';
    /** DOI hasil perluasan kutipan/referensi yang sudah dicoba (ExpandTask). */
    public const SEEN    = 'harvest_seen_dois';

    private static bool $ok = false;

    public static function ensure(PDO $pdo): void
    {
        if (self::$ok) {
            return;
        }
        $marker = dirname(__DIR__, 2) . '/writable/.harvest_schema_' . self::VERSION;
        if (is_file($marker)) {
            self::$ok = true;
            return;
        }
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        foreach (self::ddl($driver) as $sql) {
            $pdo->exec($sql);
        }
        @file_put_contents($marker, date('c'));
        self::$ok = true;
    }

    /** @return list<string> */
    private static function ddl(string $driver): array
    {
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS ' . self::JOBS . ' (
                    id            BIGSERIAL PRIMARY KEY,
                    job_type      VARCHAR(30)  NOT NULL,
                    identifier    VARCHAR(255) NOT NULL,
                    priority      SMALLINT     NOT NULL DEFAULT 5,
                    status        VARCHAR(12)  NOT NULL DEFAULT \'pending\',
                    attempts      SMALLINT     NOT NULL DEFAULT 0,
                    source        VARCHAR(40)  NOT NULL DEFAULT \'sciecola\',
                    requested_by  VARCHAR(100) NULL,
                    progress_json TEXT         NULL,
                    result_json   TEXT         NULL,
                    error         VARCHAR(500) NULL,
                    locked_by     VARCHAR(64)  NULL,
                    locked_until  TIMESTAMP    NULL,
                    run_after     TIMESTAMP    NULL,
                    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    started_at    TIMESTAMP    NULL,
                    finished_at   TIMESTAMP    NULL
                )',
                'CREATE INDEX IF NOT EXISTS idx_harvest_jobs_pick ON ' . self::JOBS . ' (status, priority, id)',
                'CREATE INDEX IF NOT EXISTS idx_harvest_jobs_ident ON ' . self::JOBS . ' (job_type, identifier)',
                'CREATE TABLE IF NOT EXISTS ' . self::RUNS . ' (
                    id           BIGSERIAL PRIMARY KEY,
                    trigger_by   VARCHAR(20)  NOT NULL,
                    started_at   TIMESTAMP    NOT NULL,
                    finished_at  TIMESTAMP    NULL,
                    duration_ms  INTEGER      NOT NULL DEFAULT 0,
                    jobs         INTEGER      NOT NULL DEFAULT 0,
                    summary_json TEXT         NULL,
                    message      VARCHAR(500) NULL
                )',
                'CREATE INDEX IF NOT EXISTS idx_harvest_runs_started ON ' . self::RUNS . ' (started_at)',
                'CREATE TABLE IF NOT EXISTS ' . self::SEEN . ' (
                    doi        VARCHAR(255) PRIMARY KEY,
                    status     VARCHAR(16)  NOT NULL,
                    checked_at TIMESTAMP    NOT NULL
                )',
            ];
        }
        $opt = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::JOBS . ' (
                id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                job_type      VARCHAR(30)  NOT NULL,
                identifier    VARCHAR(255) NOT NULL,
                priority      SMALLINT     NOT NULL DEFAULT 5,
                status        VARCHAR(12)  NOT NULL DEFAULT \'pending\',
                attempts      SMALLINT     NOT NULL DEFAULT 0,
                source        VARCHAR(40)  NOT NULL DEFAULT \'sciecola\',
                requested_by  VARCHAR(100) NULL,
                progress_json MEDIUMTEXT   NULL,
                result_json   TEXT         NULL,
                error         VARCHAR(500) NULL,
                locked_by     VARCHAR(64)  NULL,
                locked_until  DATETIME     NULL,
                run_after     DATETIME     NULL,
                created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                started_at    DATETIME     NULL,
                finished_at   DATETIME     NULL,
                INDEX idx_harvest_jobs_pick (status, priority, id),
                INDEX idx_harvest_jobs_ident (job_type, identifier)
            )' . $opt,
            'CREATE TABLE IF NOT EXISTS ' . self::RUNS . ' (
                id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                trigger_by   VARCHAR(20)  NOT NULL,
                started_at   DATETIME     NOT NULL,
                finished_at  DATETIME     NULL,
                duration_ms  INT          NOT NULL DEFAULT 0,
                jobs         INT          NOT NULL DEFAULT 0,
                summary_json TEXT         NULL,
                message      VARCHAR(500) NULL,
                INDEX idx_harvest_runs_started (started_at)
            )' . $opt,
            'CREATE TABLE IF NOT EXISTS ' . self::SEEN . ' (
                doi        VARCHAR(255) NOT NULL PRIMARY KEY,
                status     VARCHAR(16)  NOT NULL,
                checked_at DATETIME     NOT NULL
            )' . $opt,
        ];
    }

    /** Untuk uji: lupakan penanda dalam proses ini. */
    public static function reset(): void
    {
        self::$ok = false;
    }

    public static function safe(PDO $pdo): bool
    {
        try {
            self::ensure($pdo);
            return true;
        } catch (Throwable $e) {
            error_log('[HarvestSchema] ' . $e->getMessage());
            return false;
        }
    }
}
