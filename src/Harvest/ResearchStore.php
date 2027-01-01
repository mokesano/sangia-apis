<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Throwable;

/**
 * Penulis data penelitian ke database bersama — salinan setia logika tulis
 * Sciecola\Cache\CacheMigrator (sdgs-mapper/src/Cache/CacheMigrator.php: migratePayload,
 * upsertResearcherProfile, applyAffiliation, migrateWork, syncAuthors, linkOwner, syncSdgs, upsert)
 * agar hasil perayapan sangia-apis tersimpan PERSIS seperti yang dibaca Sciecola:
 *
 *   researchers          profil ORCID (profile_cache_json = personal_info + total_works), afiliasi
 *   institutions         institusi afiliasi saat ini
 *   journals             jurnal per judul
 *   publications         satu baris per DOI (karya tanpa DOI tidak disimpan)
 *   publication_authors  daftar penulis + penautan ORCID pemilik
 *   work_sdgs            klasifikasi SDG terbaru per DOI (label versi di sdg_version)
 *
 * Bentuk payload sama dengan keluaran mesin SDG Sciecola (orcid_init: personal_info + works_stubs;
 * orcid_batch: works[] berSDG). Bila logika tulis di CacheMigrator berubah, ubah juga di sini.
 */
final class ResearchStore
{
    private PDO $pdo;
    private string $driver;

    /** @var array<string,bool> */
    private array $researcherExists = [];

    /** @var array<string,int> */
    private array $journalIds = [];

    /** Tabel/kolom afiliasi (AffiliationSchema) tersedia — dipastikan di luar transaksi. */
    private bool $affiliationSchema;

    public function __construct(PDO $pdo)
    {
        $this->pdo    = $pdo;
        $this->driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->affiliationSchema = AffiliationSchema::safe($pdo);
    }

    /**
     * Menyimpan satu payload dalam satu transaksi.
     * @return array{researchers:int,publications:int,authors:int,sdg_rows:int,no_doi:int}
     */
    public function store(array $data, string $label): array
    {
        $records = ['researchers' => 0, 'publications' => 0, 'authors' => 0, 'sdg_rows' => 0, 'no_doi' => 0];
        $this->pdo->beginTransaction();
        try {
            $this->migratePayload(['name' => $label, 'type' => 'harvest', 'size' => 0, 'mtime' => time()], $data, $records);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }
        return $records;
    }

    /** Mengarahkan payload ke migrator sesuai bentuk datanya. */
    /**
     * Menyimpan karya lepas (hasil perluasan kutipan/referensi atau karya Scopus Author ID),
     * dengan atau tanpa peneliti pemilik, dalam satu transaksi.
     * @param list<array> $works karya berbentuk sama dengan karya orcid_batch
     * @return array{researchers:int,publications:int,authors:int,sdg_rows:int,no_doi:int}
     */
    public function storeWorks(array $works, ?string $ownerOrcid, string $version, bool $withSdg = true): array
    {
        $records = ['researchers' => 0, 'publications' => 0, 'authors' => 0, 'sdg_rows' => 0, 'no_doi' => 0];
        $version = self::versionLabel($version);
        $this->pdo->beginTransaction();
        try {
            if ($ownerOrcid !== null) {
                $this->ensureResearcher($ownerOrcid, null, time());
            }
            foreach ($works as $w) {
                if (is_array($w)) {
                    $this->migrateWork($w, $ownerOrcid, $version, time(), $records, $withSdg);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }
        return $records;
    }

    private function migratePayload(array $file, array $data, array &$records): string
    {
        $timestamp = self::sourceTimestamp($data, $file['mtime']);
        $version   = self::versionLabel($data['api_version'] ?? null);
        $orcid     = self::detectOrcid($data, $file['name']);

        // Artikel tunggal
        if (isset($data['doi']) && !isset($data['works']) && !isset($data['works_stubs'])) {
            $this->migrateWork($data, null, $version, $timestamp, $records);
            return $records['publications'] ? 'DOI ' . self::normalizeDoi((string) $data['doi']) : 'Artikel tanpa DOI/judul';
        }

        if ($orcid === null) {
            throw new \RuntimeException('ORCID tidak ditemukan di file maupun nama file');
        }

        $person = $data['personal_info'] ?? $data['researcher'] ?? null;
        if (is_array($person) || isset($data['researcher_sdg_summary'])) {
            $this->upsertResearcherProfile($orcid, is_array($person) ? $person : [], $data, $timestamp);
            $records['researchers']++;
        } else {
            $this->ensureResearcher($orcid, null, $timestamp);
        }

        // orcid_init: daftar karya tanpa SDG
        foreach (($data['works_stubs'] ?? []) as $stub) {
            if (is_array($stub)) {
                $this->migrateWork($stub, $orcid, $version, $timestamp, $records, false);
            }
        }

        // orcid_profile & orcid_batch: karya berSDG
        foreach (($data['works'] ?? []) as $work) {
            if (is_array($work)) {
                $this->migrateWork($work, $orcid, $version, $timestamp, $records);
            }
        }

        return sprintf('ORCID %s: %d karya', $orcid, $records['publications']);
    }

    private function upsertResearcherProfile(string $orcid, array $person, array $data, int $timestamp): void
    {
        $name = trim((string) ($person['name'] ?? ''));
        if ($name === '' || str_starts_with($name, 'Peneliti ')) {
            $name = null; // nama fallback mesin SDG, jangan timpa nama asli
        }

        $profile = $person;
        foreach (['researcher_sdg_summary', 'contributor_profile', 'researcher_sdg_contributions', 'total_works'] as $k) {
            if (isset($data[$k])) {
                $profile[$k] = $data[$k];
            }
        }
        $profile['_source_timestamp'] = date('c', $timestamp);

        $this->ensureResearcher($orcid, $name, $timestamp);

        // Hanya timpa profil bila sumber ini lebih baru dari yang tersimpan.
        $current = $this->fetchValue('SELECT profile_cache_json FROM researchers WHERE orcid = ?', [$orcid]);
        $currentTs = 0;
        if (is_string($current) && $current !== '') {
            $decoded   = json_decode($current, true);
            $currentTs = isset($decoded['_source_timestamp']) ? (int) strtotime((string) $decoded['_source_timestamp']) : 0;
        }
        if ($timestamp < $currentTs) {
            return;
        }

        [$given, $family] = $name !== null ? self::splitName($name) : [null, null];

        $sql = 'UPDATE researchers SET profile_cache_json = ?, cache_expires_at = ?, updated_at = CURRENT_TIMESTAMP'
             . ($name !== null ? ', name = ?, given_names = ?, family_name = ?' : '')
             . ' WHERE orcid = ?';
        $params = [json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), date('Y-m-d H:i:s', $timestamp + 7 * 86400)];
        if ($name !== null) {
            array_push($params, self::cut($name, 255), self::cut($given, 150), self::cut($family, 150));
        }
        $params[] = $orcid;
        $this->pdo->prepare($sql)->execute($params);

        $this->applyAffiliation($orcid, $person);
    }

    /**
     * Mengisi researchers.institution_id dan researchers.country dari afiliasi ORCID
     * (personal_info.affiliations: employment dengan address.country berupa kode ISO 3166-1
     * alpha-2, mis. "ID"). Afiliasi yang masih berjalan (tanpa tanggal selesai) diutamakan.
     * Negara disimpan sebagai kode dua huruf; frontend menerjemahkan ke nama negara.
     */
    private function applyAffiliation(string $orcid, array $person): void
    {
        $aff = self::currentAffiliation($person['affiliations'] ?? null);
        if ($aff === null) {
            return;
        }
        // Afiliasi dari artikel terbaru (tugas "affiliations") lebih diutamakan: ORCID hanya
        // mengisi selama peneliti belum punya afiliasi artikel.
        $schema = $this->affiliationSchema;
        if ($schema && $this->fetchValue('SELECT affiliation_source FROM researchers WHERE orcid = ?', [$orcid]) === 'article') {
            return;
        }
        $instId = null;
        if ($aff['name'] !== '') {
            // nama/alias yang sama (termasuk nama lain dari ROR) → institusi kanonik yang sudah ada
            $instId = $schema
                ? (new InstitutionRegistry($this->pdo))->byName(self::cut($aff['name'], 255), $aff['country'])
                : $this->fetchValue(
                    'SELECT id FROM institutions WHERE name = ? AND (country = ? OR country IS NULL) ORDER BY id LIMIT 1',
                    [self::cut($aff['name'], 255), $aff['country']]
                );
            if (!$instId) {
                $this->pdo->prepare('INSERT INTO institutions (name, country, city) VALUES (?, ?, ?)')
                    ->execute([self::cut($aff['name'], 255), $aff['country'], self::cut($aff['city'], 100)]);
                $instId = $this->pdo->lastInsertId();
            } elseif ($aff['country'] !== null) {
                $this->pdo->prepare('UPDATE institutions SET country = ? WHERE id = ? AND country IS NULL')
                    ->execute([$aff['country'], $instId]);
            }
        }
        $this->pdo->prepare(
            'UPDATE researchers SET country = COALESCE(?, country), institution_id = COALESCE(?, institution_id) WHERE orcid = ?'
        )->execute([$aff['country'], $instId !== null ? (int) $instId : null, $orcid]);
    }

    /**
     * Memilih afiliasi utama dari daftar afiliasi ORCID.
     *
     * @return array{name:string,country:?string,city:?string}|null
     */
    public static function currentAffiliation($affiliations): ?array
    {
        if (!is_array($affiliations) || $affiliations === []) {
            return null;
        }
        $best = null;
        foreach ($affiliations as $a) {
            if (!is_array($a)) {
                continue;
            }
            $name    = trim((string) ($a['organization'] ?? $a['name'] ?? $a['org'] ?? ''));
            $country = strtoupper(trim((string) ($a['address']['country'] ?? $a['country'] ?? '')));
            $country = preg_match('/^[A-Z]{2}$/', $country) ? $country : null;
            if ($name === '' && $country === null) {
                continue;
            }
            $current = !empty($a['is_current']) || (array_key_exists('end_date', $a) && empty($a['end_date']));
            $cand = [
                'name'    => $name,
                'country' => $country,
                'city'    => isset($a['address']['city']) ? trim((string) $a['address']['city']) : null,
                'score'   => ($current ? 2 : 0) + ($country !== null ? 1 : 0),
            ];
            if ($best === null || $cand['score'] > $best['score']) {
                $best = $cand;
            }
        }
        if ($best === null) {
            return null;
        }
        unset($best['score']);
        return $best;
    }

    /** Memastikan baris researchers ada (nama sementara = ORCID bila belum diketahui). */
    private function ensureResearcher(string $orcid, ?string $name, int $timestamp): void
    {
        if (!empty($this->researcherExists[$orcid])) {
            return;
        }
        $exists = $this->fetchValue('SELECT 1 FROM researchers WHERE orcid = ?', [$orcid]);
        if (!$exists) {
            [$given, $family] = $name !== null ? self::splitName($name) : [null, null];
            $this->pdo->prepare(
                'INSERT INTO researchers (orcid, name, given_names, family_name, cache_expires_at) VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $orcid,
                self::cut($name ?? $orcid, 255),
                self::cut($given, 150),
                self::cut($family, 150),
                date('Y-m-d H:i:s', $timestamp + 7 * 86400),
            ]);
        }
        $this->researcherExists[$orcid] = true;
    }

    private function researcherKnown(string $orcid): bool
    {
        if (!isset($this->researcherExists[$orcid])) {
            $this->researcherExists[$orcid] = (bool) $this->fetchValue('SELECT 1 FROM researchers WHERE orcid = ?', [$orcid]);
        }
        return $this->researcherExists[$orcid];
    }

    private function migrateWork(
        array $work,
        ?string $ownerOrcid,
        string $version,
        int $timestamp,
        array &$records,
        bool $withSdg = true
    ): void {
        $doi = self::normalizeDoi((string) ($work['doi'] ?? ''));
        if ($doi === '') {
            $records['no_doi']++;
            return; // karya tanpa DOI tidak dimigrasikan
        }

        $title = $work['title'] ?? '';
        if (is_array($title)) {
            $title = (string) ($title[0] ?? '');
        }
        $title = trim(html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($title === '') {
            return;
        }

        $journalTitle = trim((string) ($work['journal'] ?? $work['journal_title'] ?? ''));
        $journalId    = $journalTitle !== '' ? $this->journalId($journalTitle, $work['publisher'] ?? null) : null;

        $abstract = trim((string) ($work['abstract'] ?? ''));
        $year     = self::extractYear($work);
        $type     = $work['work_type'] ?? $work['type'] ?? null;
        $cited    = isset($work['cited_by_count']) && is_numeric($work['cited_by_count']) ? (int) $work['cited_by_count'] : 0;

        $raw = $work;
        unset($raw['detailed_analysis']); // detail SDG disimpan di work_sdgs

        $this->upsert('publications', [
            'doi'              => $doi,
            'title'            => self::cut($title, 1024),
            'abstract'         => $abstract !== '' ? $abstract : null,
            'publication_year' => $year,
            'type'             => self::cut(is_string($type) && $type !== '' ? $type : null, 50),
            'journal_id'       => $journalId,
            'volume'           => self::cut(self::str($work['volume'] ?? null), 20),
            'issue'            => self::cut(self::str($work['issue'] ?? null), 20),
            'pages'            => self::cut(self::str($work['pages'] ?? null), 50),
            'publisher'        => self::cut(self::str($work['publisher'] ?? null), 255),
            'citation_count'   => $cited,
            'raw_data_json'    => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ], ['doi'], [
            'title'            => 'keep_longer',
            'abstract'         => 'coalesce',
            'publication_year' => 'coalesce',
            'type'             => 'coalesce',
            'journal_id'       => 'coalesce',
            'volume'           => 'coalesce',
            'issue'            => 'coalesce',
            'pages'            => 'coalesce',
            'publisher'        => 'coalesce',
            'citation_count'   => 'greatest',
            'raw_data_json'    => 'new',
        ]);
        $records['publications']++;

        $records['authors'] += $this->syncAuthors($doi, $work, $ownerOrcid);

        if ($withSdg) {
            $records['sdg_rows'] += $this->syncSdgs($doi, $work, $version, $timestamp);
        }
    }

    private function journalId(string $title, mixed $publisher): int
    {
        $title = self::cut($title, 512);
        $key   = mb_strtolower($title);
        if (isset($this->journalIds[$key])) {
            return $this->journalIds[$key];
        }
        $id = $this->fetchValue('SELECT id FROM journals WHERE title = ? LIMIT 1', [$title]);
        if (!$id) {
            $this->pdo->prepare('INSERT INTO journals (title, publisher) VALUES (?, ?)')
                ->execute([$title, self::cut(self::str($publisher), 255)]);
            $id = $this->pdo->lastInsertId();
        }
        return $this->journalIds[$key] = (int) $id;
    }

    /**
     * Menulis daftar penulis. Daftar diganti hanya bila sumber baru setidaknya selengkap yang ada.
     * Pemilik ORCID file dicocokkan ke salah satu penulis berdasarkan nama.
     */
    private function syncAuthors(string $doi, array $work, ?string $ownerOrcid): int
    {
        $authors = self::parseAuthors($work['contributors'] ?? $work['authors'] ?? []);
        $existing = (int) $this->fetchValue('SELECT COUNT(*) FROM publication_authors WHERE doi = ?', [$doi]);

        if ($authors === [] && $existing === 0 && $ownerOrcid !== null) {
            // Karya stub tanpa daftar penulis: catat pemilik ORCID sebagai penulis.
            $ownerName = (string) $this->fetchValue('SELECT name FROM researchers WHERE orcid = ?', [$ownerOrcid]);
            $authors   = [['name' => $ownerName !== '' ? $ownerName : $ownerOrcid, 'orcid' => $ownerOrcid]];
        }

        if ($authors !== [] && count($authors) >= $existing) {
            $this->pdo->prepare('DELETE FROM publication_authors WHERE doi = ?')->execute([$doi]);
            $ins = $this->pdo->prepare(
                'INSERT INTO publication_authors (doi, orcid, name, given_names, family_name, sequence) VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach (array_values($authors) as $i => $a) {
                $orcid = $a['orcid'] && $this->researcherKnown($a['orcid']) ? $a['orcid'] : null;
                [$given, $family] = self::splitName($a['name']);
                $ins->execute([$doi, $orcid, self::cut($a['name'], 255), self::cut($given, 150), self::cut($family, 150), min($i + 1, 255)]);
            }
            $written = count($authors);
        } else {
            $written = 0;
        }

        if ($ownerOrcid !== null) {
            $this->linkOwner($doi, $ownerOrcid);
        }

        return $written;
    }

    /** Menautkan pemilik ORCID ke baris penulis yang namanya cocok. */
    private function linkOwner(string $doi, string $ownerOrcid): void
    {
        if ($this->fetchValue('SELECT 1 FROM publication_authors WHERE doi = ? AND orcid = ?', [$doi, $ownerOrcid])) {
            return;
        }
        $ownerName = (string) $this->fetchValue('SELECT name FROM researchers WHERE orcid = ?', [$ownerOrcid]);
        $ownerTokens = self::nameTokens($ownerName);
        if ($ownerTokens === []) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT id, name FROM publication_authors WHERE doi = ? AND orcid IS NULL ORDER BY sequence');
        $stmt->execute([$doi]);
        $best = null;
        $bestScore = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $score = count(array_intersect($ownerTokens, self::nameTokens((string) $row['name'])));
            if ($score > $bestScore) {
                $best = (int) $row['id'];
                $bestScore = $score;
            }
        }
        if ($best !== null) {
            $this->pdo->prepare('UPDATE publication_authors SET orcid = ? WHERE id = ?')->execute([$ownerOrcid, $best]);
        }
    }

    /**
     * Menyimpan SDG hasil klasifikasi. Satu DOI hanya menyimpan klasifikasi terbaru.
     */
    private function syncSdgs(string $doi, array $work, string $version, int $timestamp): int
    {
        $confidence = is_array($work['sdg_confidence'] ?? null) ? $work['sdg_confidence'] : [];
        $sdgs       = is_array($work['sdgs'] ?? null) ? $work['sdgs'] : null;

        // Format v5.2.2 (ringkas): hanya sdg_scores
        if ($sdgs === null && is_array($work['sdg_scores'] ?? null)) {
            $sdgs = [];
            foreach ($work['sdg_scores'] as $code => $score) {
                if (is_numeric($score) && (float) $score >= 0.30) {
                    $sdgs[] = $code;
                    $confidence[$code] = (float) $score;
                }
            }
        }
        if ($sdgs === null) {
            return 0; // tidak ada hasil klasifikasi di sumber ini
        }

        $latest = $this->fetchValue('SELECT MAX(classified_at) FROM work_sdgs WHERE doi = ?', [$doi]);
        if ($latest && strtotime((string) $latest) > $timestamp) {
            return 0; // sudah ada klasifikasi yang lebih baru
        }

        $this->pdo->prepare('DELETE FROM work_sdgs WHERE doi = ?')->execute([$doi]);

        $detailed     = is_array($work['detailed_analysis'] ?? null) ? $work['detailed_analysis'] : [];
        $contributors = is_array($work['contributor_types'] ?? null) ? $work['contributor_types'] : [];
        $pathways     = is_array($work['contribution_pathways'] ?? null) ? $work['contribution_pathways'] : [];

        $ins = $this->pdo->prepare(
            'INSERT INTO work_sdgs (doi, sdg_number, sdg_version, confidence, classification_detail, classified_at) VALUES (?, ?, ?, ?, ?, ?)'
        );

        $written = 0;
        $seen    = [];
        foreach ($sdgs as $code) {
            $n = (int) preg_replace('/\D/', '', (string) $code);
            if ($n < 1 || $n > 17 || isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $key  = 'SDG' . $n;
            $conf = isset($confidence[$key]) && is_numeric($confidence[$key])
                ? max(0.0, min(1.0, (float) $confidence[$key]))
                : null;
            $detail = array_filter([
                'analysis'             => $detailed[$key] ?? null,
                'contributor_type'     => $contributors[$key] ?? null,
                'contribution_pathway' => $pathways[$key] ?? null,
                'source_version'       => $version,
            ], static fn ($v) => $v !== null);

            $ins->execute([
                $doi, $n, $version,
                $conf !== null ? round($conf, 4) : null,
                json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                date('Y-m-d H:i:s', $timestamp),
            ]);
            $written++;
        }
        return $written;
    }

    /**
     * INSERT … ON DUPLICATE KEY / ON CONFLICT dengan strategi per kolom:
     * new | coalesce | greatest | keep_longer
     *
     * @param array<string,mixed>  $row
     * @param list<string>         $keys
     * @param array<string,string> $strategy
     */
    private function upsert(string $table, array $row, array $keys, array $strategy): void
    {
        $cols   = array_keys($row);
        $sql    = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $cols),
            implode(', ', array_fill(0, count($cols), '?'))
        );

        $mysql = $this->driver === 'mysql';
        $sets  = [];
        foreach ($strategy as $col => $how) {
            $new = $mysql ? "VALUES({$col})" : "excluded.{$col}";
            $old = $mysql ? $col : "{$table}.{$col}";
            $max = $this->driver === 'sqlite' ? 'MAX' : 'GREATEST';
            $len = $this->driver === 'mysql' ? 'CHAR_LENGTH' : 'LENGTH';
            $sets[] = $col . ' = ' . match ($how) {
                'coalesce'    => "COALESCE({$new}, {$old})",
                'greatest'    => "{$max}(COALESCE({$old}, 0), COALESCE({$new}, 0))",
                'keep_longer' => "CASE WHEN {$old} IS NULL OR {$len}({$new}) > {$len}({$old}) THEN {$new} ELSE {$old} END",
                default       => $new,
            };
        }

        $sql .= $mysql
            ? ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets)
            : ' ON CONFLICT (' . implode(', ', $keys) . ') DO UPDATE SET ' . implode(', ', $sets);

        $this->pdo->prepare($sql)->execute(array_values($row));
    }

    private function fetchValue(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $v = $stmt->fetchColumn();
        return $v === false ? null : $v;
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public static function normalizeDoi(string $doi): string
    {
        $doi = trim($doi);
        $doi = preg_replace('#^(https?://)?(dx\.)?doi\.org/#i', '', $doi) ?? $doi;
        $doi = preg_replace('/^doi:\s*/i', '', $doi) ?? $doi;
        $doi = strtolower(trim($doi));
        return str_starts_with($doi, '10.') ? mb_substr($doi, 0, 512) : '';
    }

    public static function detectOrcid(array $data, string $fileName): ?string
    {
        $candidates = [
            $data['orcid'] ?? null,
            $data['personal_info']['orcid'] ?? null,
            $data['researcher']['orcid'] ?? null,
        ];
        if (preg_match('/(\d{4}-\d{4}-\d{4}-\d{3}[\dX])/i', $fileName, $m)) {
            $candidates[] = $m[1];
        }
        foreach ($candidates as $c) {
            if (is_string($c) && preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/i', trim($c))) {
                return strtoupper(trim($c));
            }
        }
        return null;
    }

    /** Label versi pendek untuk work_sdgs.sdg_version (VARCHAR 10). */
    public static function versionLabel(mixed $apiVersion): string
    {
        if (is_string($apiVersion) && preg_match('/v?(\d+(?:\.\d+){0,2})/i', $apiVersion, $m)) {
            return substr('v' . $m[1], 0, 10);
        }
        return 'legacy';
    }

    public static function sourceTimestamp(array $data, int $fallback): int
    {
        $ts = isset($data['timestamp']) ? strtotime((string) $data['timestamp']) : false;
        return $ts ?: $fallback;
    }

    public static function extractYear(array $work): ?int
    {
        foreach (['year', 'publication_year'] as $k) {
            if (isset($work[$k]) && is_numeric($work[$k])) {
                $y = (int) $work[$k];
                return ($y >= 1900 && $y <= 2100) ? $y : null;
            }
        }
        if (!empty($work['published_date']) && preg_match('/^(\d{4})/', (string) $work['published_date'], $m)) {
            return (int) $m[1];
        }
        return null;
    }

    /**
     * @param mixed $list  ['Nama', ...] atau [['name'=>..., 'orcid'=>...], ...]
     * @return list<array{name:string,orcid:?string}>
     */
    public static function parseAuthors(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $a) {
            $name  = is_array($a) ? ($a['name'] ?? '') : $a;
            $orcid = is_array($a) ? ($a['orcid'] ?? null) : null;
            $name  = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $orcid = is_string($orcid) && preg_match('/(\d{4}-\d{4}-\d{4}-\d{3}[\dX])/i', $orcid, $m) ? strtoupper($m[1]) : null;
            $out[] = ['name' => $name, 'orcid' => $orcid];
        }
        return $out;
    }

    /**
     * "Barbosa, Cássia H." → ["Cássia H.", "Barbosa"]; "Susiana Susiana" → ["Susiana", "Susiana"]
     * @return array{0:?string,1:?string}
     */
    public static function splitName(?string $name): array
    {
        $name = trim((string) $name);
        if ($name === '') {
            return [null, null];
        }
        if (str_contains($name, ',')) {
            [$family, $given] = array_map('trim', explode(',', $name, 2));
            return [$given !== '' ? $given : null, $family];
        }
        $parts = preg_split('/\s+/', $name) ?: [$name];
        if (count($parts) === 1) {
            return [null, $parts[0]];
        }
        $family = array_pop($parts);
        return [implode(' ', $parts), $family];
    }

    /** @return list<string> token nama (huruf kecil, tanpa aksen, ≥3 huruf) */
    public static function nameTokens(string $name): array
    {
        $ascii = function_exists('iconv') ? (@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name) : $name;
        $tokens = preg_split('/[^a-z]+/', strtolower($ascii)) ?: [];
        return array_values(array_unique(array_filter($tokens, static fn ($t) => strlen($t) >= 3)));
    }

    private static function str(mixed $v): ?string
    {
        if ($v === null || is_array($v)) {
            return null;
        }
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    private static function cut(?string $v, int $len): ?string
    {
        return $v === null ? null : mb_substr($v, 0, $len);
    }
}
