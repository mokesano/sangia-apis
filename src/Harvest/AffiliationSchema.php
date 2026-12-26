<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Throwable;

/**
 * Tabel & kolom afiliasi penulis dan sinkronisasi ROR di database bersama (dipakai Sciecola untuk
 * tampilan). Dibuat otomatis sekali oleh harvester (penanda writable/.affiliation_schema_<VERSION>);
 * MySQL/MariaDB, PostgreSQL, SQLite.
 *
 *   publication_affiliations  afiliasi setiap penulis pada setiap artikel (OpenAlex authorships,
 *                             cadangan Crossref author.affiliation). Satu baris per penulis per
 *                             institusi; raw_name = teks afiliasi asli; orcid = peneliti Sciecola
 *                             yang cocok dengan penulis itu (bila ada).
 *   affiliation_lookups       DOI yang sudah dicari afiliasinya (status ok | empty | not_found)
 *                             + tanggal terbit lengkap (pub_date) untuk menentukan artikel terbaru.
 *   researcher_affiliations   afiliasi yang ditampilkan untuk peneliti = afiliasi pada artikel
 *                             terbitan paling baru (bisa lebih dari satu; ord 0 = utama).
 *   institution_aliases       nama lain institusi dari ROR (label bahasa lain, alias, akronim) dan
 *                             nama-nama yang digabungkan, untuk mencocokkan penulisan berbeda.
 *   affiliation_raw_matches   teks afiliasi tanpa ROR yang sudah dicocokkan ke ROR (tugas "ror"):
 *                             status ok | not_found, ror_id hasilnya.
 *
 *   institutions.merged_into     id institusi kanonik bila baris ini duplikat (ROR sama); baris
 *                                lama tidak dihapus agar tautan /institutions/<kode> tetap berlaku.
 *   institutions.ror_checked_at  terakhir dicocokkan/disegarkan dengan ROR; ror_status ok | not_found
 *   researchers.affiliation_source  article (dari artikel terbaru) | NULL (masih dari ORCID)
 *   researchers.affiliation_doi     DOI artikel sumber afiliasi
 */
final class AffiliationSchema
{
    public const VERSION = 'v1';
    public const AFFIL   = 'publication_affiliations';
    public const LOOKUPS = 'affiliation_lookups';
    public const CURRENT = 'researcher_affiliations';
    public const ALIASES = 'institution_aliases';
    public const RAW     = 'affiliation_raw_matches';

    private static bool $ok = false;

    public static function ensure(PDO $pdo): void
    {
        if (self::$ok) {
            return;
        }
        $marker = dirname(__DIR__, 2) . '/writable/.affiliation_schema_' . self::VERSION;
        if (is_file($marker)) {
            self::$ok = true;
            return;
        }
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        foreach (self::tables($driver) as $sql) {
            $pdo->exec($sql);
        }
        $date = $driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME';
        $int  = $driver === 'mysql' ? 'INT UNSIGNED' : 'INTEGER';
        self::addColumn($pdo, 'institutions', 'merged_into', $int . ' NULL');
        self::addColumn($pdo, 'institutions', 'ror_checked_at', $date . ' NULL');
        self::addColumn($pdo, 'institutions', 'ror_status', 'VARCHAR(16) NULL');
        self::addColumn($pdo, 'researchers', 'affiliation_source', 'VARCHAR(16) NULL');
        self::addColumn($pdo, 'researchers', 'affiliation_doi', 'VARCHAR(512) NULL');
        self::index($pdo, 'CREATE INDEX idx_institutions_merged ON institutions (merged_into)');
        @file_put_contents($marker, date('c'));
        self::$ok = true;
    }

    public static function safe(PDO $pdo): bool
    {
        try {
            self::ensure($pdo);
            return true;
        } catch (Throwable $e) {
            error_log('[AffiliationSchema] ' . $e->getMessage());
            return false;
        }
    }

    /** Untuk uji: lupakan penanda dalam proses ini. */
    public static function reset(): void
    {
        self::$ok = false;
    }

    private static function addColumn(PDO $pdo, string $table, string $column, string $type): void
    {
        try {
            $pdo->query("SELECT {$column} FROM {$table} WHERE 1 = 0");
            return; // sudah ada
        } catch (Throwable) {
        }
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$type}");
    }

    private static function index(PDO $pdo, string $sql): void
    {
        try {
            $pdo->exec($sql);
        } catch (Throwable) {
            // indeks sudah ada
        }
    }

    /** @return list<string> */
    private static function tables(string $driver): array
    {
        if ($driver === 'mysql') {
            $opt = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            return [
                'CREATE TABLE IF NOT EXISTS ' . self::AFFIL . ' (
                    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    doi             VARCHAR(512)  NOT NULL,
                    author_position SMALLINT      NOT NULL DEFAULT 0,
                    author_name     VARCHAR(255)  NULL,
                    orcid           VARCHAR(20)   NULL,
                    institution_id  INT UNSIGNED  NULL,
                    ror_id          VARCHAR(100)  NULL,
                    raw_name        VARCHAR(500)  NULL,
                    country         VARCHAR(2)    NULL,
                    source          VARCHAR(16)   NOT NULL,
                    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_pubaff_doi (doi(191)),
                    INDEX idx_pubaff_orcid (orcid),
                    INDEX idx_pubaff_inst (institution_id)
                )' . $opt,
                'CREATE TABLE IF NOT EXISTS ' . self::LOOKUPS . ' (
                    doi        VARCHAR(512) NOT NULL PRIMARY KEY,
                    status     VARCHAR(16)  NOT NULL,
                    source     VARCHAR(16)  NULL,
                    pub_date   VARCHAR(10)  NULL,
                    checked_at DATETIME     NOT NULL
                )' . $opt,
                'CREATE TABLE IF NOT EXISTS ' . self::CURRENT . ' (
                    orcid            VARCHAR(20)  NOT NULL,
                    ord              SMALLINT     NOT NULL,
                    institution_id   INT UNSIGNED NULL,
                    raw_name         VARCHAR(500) NULL,
                    doi              VARCHAR(512) NOT NULL,
                    publication_year SMALLINT     NULL,
                    updated_at       DATETIME     NOT NULL,
                    PRIMARY KEY (orcid, ord),
                    INDEX idx_resaff_inst (institution_id)
                )' . $opt,
                'CREATE TABLE IF NOT EXISTS ' . self::ALIASES . ' (
                    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    institution_id INT UNSIGNED NOT NULL,
                    alias          VARCHAR(255) NOT NULL,
                    kind           VARCHAR(16)  NOT NULL,
                    lang           VARCHAR(10)  NULL,
                    UNIQUE KEY uq_instalias (institution_id, alias(150)),
                    INDEX idx_instalias_alias (alias(150))
                )' . $opt,
                'CREATE TABLE IF NOT EXISTS ' . self::RAW . ' (
                    raw_hash   CHAR(40)     NOT NULL PRIMARY KEY,
                    raw_name   VARCHAR(500) NOT NULL,
                    status     VARCHAR(16)  NOT NULL,
                    ror_id     VARCHAR(100) NULL,
                    checked_at DATETIME     NOT NULL
                )' . $opt,
            ];
        }
        $pk   = $driver === 'pgsql' ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $date = $driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME';
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::AFFIL . " (
                id              {$pk},
                doi             VARCHAR(512)  NOT NULL,
                author_position SMALLINT      NOT NULL DEFAULT 0,
                author_name     VARCHAR(255)  NULL,
                orcid           VARCHAR(20)   NULL,
                institution_id  INTEGER       NULL,
                ror_id          VARCHAR(100)  NULL,
                raw_name        VARCHAR(500)  NULL,
                country         VARCHAR(2)    NULL,
                source          VARCHAR(16)   NOT NULL,
                created_at      {$date}       NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            'CREATE INDEX IF NOT EXISTS idx_pubaff_doi ON ' . self::AFFIL . ' (doi)',
            'CREATE INDEX IF NOT EXISTS idx_pubaff_orcid ON ' . self::AFFIL . ' (orcid)',
            'CREATE INDEX IF NOT EXISTS idx_pubaff_inst ON ' . self::AFFIL . ' (institution_id)',
            'CREATE TABLE IF NOT EXISTS ' . self::LOOKUPS . " (
                doi        VARCHAR(512) NOT NULL PRIMARY KEY,
                status     VARCHAR(16)  NOT NULL,
                source     VARCHAR(16)  NULL,
                pub_date   VARCHAR(10)  NULL,
                checked_at {$date}      NOT NULL
            )",
            'CREATE TABLE IF NOT EXISTS ' . self::CURRENT . " (
                orcid            VARCHAR(20)  NOT NULL,
                ord              SMALLINT     NOT NULL,
                institution_id   INTEGER      NULL,
                raw_name         VARCHAR(500) NULL,
                doi              VARCHAR(512) NOT NULL,
                publication_year SMALLINT     NULL,
                updated_at       {$date}      NOT NULL,
                PRIMARY KEY (orcid, ord)
            )",
            'CREATE INDEX IF NOT EXISTS idx_resaff_inst ON ' . self::CURRENT . ' (institution_id)',
            'CREATE TABLE IF NOT EXISTS ' . self::ALIASES . " (
                id             {$pk},
                institution_id INTEGER      NOT NULL,
                alias          VARCHAR(255) NOT NULL,
                kind           VARCHAR(16)  NOT NULL,
                lang           VARCHAR(10)  NULL,
                UNIQUE (institution_id, alias)
            )",
            'CREATE INDEX IF NOT EXISTS idx_instalias_alias ON ' . self::ALIASES . ' (alias)',
            'CREATE TABLE IF NOT EXISTS ' . self::RAW . " (
                raw_hash   CHAR(40)     NOT NULL PRIMARY KEY,
                raw_name   VARCHAR(500) NOT NULL,
                status     VARCHAR(16)  NOT NULL,
                ror_id     VARCHAR(100) NULL,
                checked_at {$date}      NOT NULL
            )",
        ];
    }
}
