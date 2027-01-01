<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest\Tasks;

use PDO;
use Sangia\Api\Harvest\AffiliationSchema;
use Sangia\Api\Harvest\InstitutionRegistry;
use Sangia\Api\Harvest\ResearchStore;
use Sangia\Api\Harvest\Ror;
use Sangia\Core\Shared\ApiClients\ParallelHttp;
use Throwable;

/**
 * Tugas harvester "affiliations": afiliasi peneliti diambil dari ARTIKEL, bukan dari ORCID.
 *
 * Setiap artikel dicari afiliasi semua penulisnya — artikel yang ditulis peneliti Sciecola
 * (publication_authors.orcid terisi) didahulukan, lalu artikel lain (karya pengutip/rujukan),
 * karena negara semua penulis dipakai analisis kolaborasi (/trends-analysis):
 *   1. OpenAlex works (50 DOI per permintaan): authorships[].institutions (nama + ROR ID +
 *      negara) dan raw_affiliation_strings; publication_date dipakai untuk urutan artikel terbaru.
 *   2. Cadangan Crossref (DOI yang tidak dikenal OpenAlex): author[].affiliation[].name (+ ROR
 *      bila diberikan penerbit).
 * Penulis dicocokkan ke peneliti lewat ORCID, lalu lewat nama (token nama yang sama).
 *
 * Afiliasi yang ditampilkan untuk peneliti (researcher_affiliations; researchers.institution_id =
 * yang pertama) = afiliasi pada artikel terbitan paling baru yang memuat afiliasinya, satu atau
 * lebih. Afiliasi ORCID hanya dipakai selama belum ada afiliasi dari artikel.
 * Institusi dicari/dibuat menurut ROR ID (InstitutionRegistry); teks afiliasi tanpa ROR
 * dicocokkan ke ROR oleh tugas "ror".
 *
 * Urutan: artikel terbaru dulu. DOI tanpa afiliasi atau tidak dikenal kedua sumber dicoba lagi
 * setelah RETRY_DAYS.
 */
final class AffiliationTask
{
    public const BATCH = 50;
    private const CROSSREF_PER_ROUND = 15;
    private const RETRY_DAYS = 60;

    private InstitutionRegistry $registry;

    public function __construct(private PDO $pdo)
    {
        AffiliationSchema::ensure($pdo);
        $this->registry = new InstitutionRegistry($pdo);
    }

    public function pendingCount(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM publications p WHERE ' . self::pendingWhere());
        $st->execute([self::retryCutoff()]);
        return (int) $st->fetchColumn();
    }

    /** @return list<string> */
    public function candidates(int $limit): array
    {
        $st = $this->pdo->prepare(
            'SELECT p.doi FROM publications p WHERE ' . self::pendingWhere() . '
             ORDER BY CASE WHEN EXISTS (SELECT 1 FROM publication_authors a WHERE a.doi = p.doi AND a.orcid IS NOT NULL) THEN 0 ELSE 1 END,
                      CASE WHEN p.publication_year IS NULL THEN 1 ELSE 0 END, p.publication_year DESC, p.doi
             LIMIT ' . max(1, $limit)
        );
        $st->execute([self::retryCutoff()]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function step(float $budget): array
    {
        if (($until = CitationTask::pausedUntil()) !== null) {
            return ['ran' => false, 'skipped' => 'OpenAlex menolak sementara (HTTP 429); dilanjutkan setelah ' . date('Y-m-d H:i', $until)];
        }
        $deadline = microtime(true) + $budget;
        $out = ['ran' => false, 'checked' => 0, 'found' => 0, 'crossref' => 0, 'not_found' => 0, 'researchers' => 0];
        $touched = [];
        $tried = [];
        while (microtime(true) < $deadline - 8) {
            // DOI yang sudah dicoba di putaran ini (mis. gagal jaringan) tidak diambil lagi
            $dois = array_slice(array_values(array_diff($this->candidates(self::BATCH + count($tried)), array_keys($tried))), 0, self::BATCH);
            if ($dois === []) {
                break;
            }
            $tried += array_fill_keys($dois, true);
            $out['ran'] = true;
            $err = null; // diisi fromOpenAlex() (by-reference); diinisialisasi agar jelas bagi linter
            $works = $this->fromOpenAlex($dois, $err);
            if ($err !== null) {
                $out['error'] = $err;
                break;
            }
            $missing = array_values(array_diff($dois, array_keys($works)));
            if ($missing !== []) {
                foreach ($this->fromCrossref(array_slice($missing, 0, self::CROSSREF_PER_ROUND)) as $doi => $w) {
                    if ($w === null) {
                        continue; // gagal jaringan: dicoba putaran berikutnya
                    }
                    $works[$doi] = $w; // false = tidak dikenal Crossref (404) → ditandai not_found di bawah
                    $out['crossref'] += is_array($w) && $w['rows'] !== [] ? 1 : 0;
                }
            }
            foreach ($dois as $doi) {
                if (!array_key_exists($doi, $works)) {
                    continue;
                }
                $w = $works[$doi];
                $out['checked']++;
                if ($w === false) {
                    $this->mark($doi, 'not_found', null, null);
                    $out['not_found']++;
                    continue;
                }
                foreach ($this->store($doi, $w) as $orcid) {
                    $touched[$orcid] = true;
                }
                if ($w['rows'] !== []) {
                    $out['found']++;
                }
            }
        }
        foreach (array_keys($touched) as $orcid) {
            if (self::refresh($this->pdo, $this->registry, (string) $orcid)) {
                $out['researchers']++;
            }
        }
        $out['remaining'] = $this->pendingCount();
        return $out;
    }

    /**
     * Afiliasi tampilan peneliti dari artikel terbaru. true bila ada afiliasi artikel.
     */
    public static function refresh(PDO $pdo, InstitutionRegistry $registry, string $orcid): bool
    {
        $st = $pdo->prepare(
            'SELECT pa.doi, pa.institution_id, pa.raw_name, p.publication_year
             FROM ' . AffiliationSchema::AFFIL . ' pa
             JOIN publications p ON p.doi = pa.doi
             LEFT JOIN ' . AffiliationSchema::LOOKUPS . ' l ON l.doi = pa.doi
             WHERE pa.orcid = ?
             ORDER BY CASE WHEN p.publication_year IS NULL THEN 1 ELSE 0 END, p.publication_year DESC,
                      COALESCE(l.pub_date, \'\') DESC, pa.doi, pa.id'
        );
        $st->execute([$orcid]);
        $rows = [];
        $doi = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $doi ??= (string) $r['doi'];
            if ((string) $r['doi'] !== $doi) {
                break;
            }
            $rows[] = $r;
        }
        if ($rows === []) {
            return false;
        }
        $list = [];
        $seen = [];
        foreach ($rows as $r) {
            $inst = $r['institution_id'] !== null ? $registry->canonical((int) $r['institution_id']) : null;
            $key = $inst !== null ? 'i' . $inst : 'r' . InstitutionRegistry::key((string) $r['raw_name']);
            if (isset($seen[$key]) || ($inst === null && trim((string) $r['raw_name']) === '')) {
                continue;
            }
            $seen[$key] = true;
            $list[] = ['institution_id' => $inst, 'raw_name' => $inst === null ? mb_substr((string) $r['raw_name'], 0, 500) : null];
        }
        // institusi yang sudah dikenali didahulukan sebagai afiliasi utama
        usort($list, static fn ($a, $b) => ($a['institution_id'] === null) <=> ($b['institution_id'] === null));
        $year = $rows[0]['publication_year'] !== null ? (int) $rows[0]['publication_year'] : null;
        $now = date('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM ' . AffiliationSchema::CURRENT . ' WHERE orcid = ?')->execute([$orcid]);
            $ins = $pdo->prepare('INSERT INTO ' . AffiliationSchema::CURRENT . ' (orcid, ord, institution_id, raw_name, doi, publication_year, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($list as $i => $a) {
                $ins->execute([$orcid, $i, $a['institution_id'], $a['raw_name'], $doi, $year, $now]);
            }
            $primary = $list[0]['institution_id'] ?? null;
            if ($primary !== null) {
                $c = $pdo->prepare('SELECT country FROM institutions WHERE id = ?');
                $c->execute([$primary]);
                $country = $c->fetchColumn();
                $country = is_string($country) && preg_match('/^[A-Z]{2}$/', $country) ? $country : null;
                $pdo->prepare(
                    'UPDATE researchers SET institution_id = ?, country = COALESCE(?, country), affiliation_source = \'article\', affiliation_doi = ? WHERE orcid = ?'
                )->execute([$primary, $country, $doi, $orcid]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return true;
    }

    // ── sumber ──────────────────────────────────────────────────────────────

    /**
     * @param list<string> $dois
     * @return array<string, array{pub_date:?string,source:string,rows:list<array>}> DOI yang dikenal OpenAlex
     */
    private function fromOpenAlex(array $dois, ?string &$error): array
    {
        $error = null;
        $batch = [];
        $single = [];
        foreach ($dois as $d) {
            if (strpbrk($d, '|,') === false) {
                $batch[] = $d;
            } else {
                $single[] = $d;
            }
        }
        $select = 'select=doi,publication_date,authorships';
        $req = [];
        if ($batch !== []) {
            $req['batch'] = ['url' => 'https://api.openalex.org/works?filter=doi:' . rawurlencode(implode('|', $batch))
                . '&per-page=' . self::BATCH . '&' . $select . '&' . ParallelHttp::openAlexAuth()];
        }
        foreach ($single as $i => $d) {
            $req['s' . $i] = ['url' => 'https://api.openalex.org/works/doi:' . rawurlencode($d) . '?' . $select . '&' . ParallelHttp::openAlexAuth()];
        }
        $res = ParallelHttp::getJson($req, 4, 25);
        $codes = ParallelHttp::$lastCodes;
        if (($codes['batch'] ?? 200) === 429) {
            $until = CitationTask::pause(['retry_after' => ParallelHttp::$lastRetryAfter['batch'] ?? 0, 'message' => 'affiliations']);
            $error = 'OpenAlex HTTP 429 — dijeda sampai ' . date('Y-m-d H:i', $until);
            return [];
        }
        if ($batch !== [] && !is_array($res['batch'] ?? null)) {
            $error = 'OpenAlex HTTP ' . (int) ($codes['batch'] ?? 0);
            return [];
        }
        $items = (array) ($res['batch']['results'] ?? []);
        foreach ($single as $i => $_) {
            if (is_array($res['s' . $i] ?? null)) {
                $items[] = $res['s' . $i];
            }
        }
        $out = [];
        foreach ($items as $w) {
            $doi = ParallelHttp::cleanDoi((string) ($w['doi'] ?? ''));
            $doi = ResearchStore::normalizeDoi($doi);
            if ($doi === '' || !in_array($doi, $dois, true)) {
                continue;
            }
            $rows = [];
            foreach ((array) ($w['authorships'] ?? []) as $pos => $a) {
                $author = [
                    'position' => (int) $pos,
                    'name'     => trim((string) ($a['author']['display_name'] ?? $a['raw_author_name'] ?? '')),
                    'orcid'    => self::orcid((string) ($a['author']['orcid'] ?? '')),
                ];
                $insts = array_values(array_filter((array) ($a['institutions'] ?? []), 'is_array'));
                if ($insts !== []) {
                    foreach ($insts as $inst) {
                        $rows[] = $author + [
                            'ror'     => Ror::normalizeId((string) ($inst['ror'] ?? '')),
                            'name_i'  => trim((string) ($inst['display_name'] ?? '')),
                            'country' => self::country((string) ($inst['country_code'] ?? '')),
                            'raw'     => null,
                        ];
                    }
                    continue;
                }
                foreach ((array) ($a['raw_affiliation_strings'] ?? []) as $raw) {
                    if (trim((string) $raw) !== '') {
                        $rows[] = $author + ['ror' => null, 'name_i' => '', 'country' => null, 'raw' => trim((string) $raw)];
                    }
                }
            }
            $date = (string) ($w['publication_date'] ?? '');
            $out[$doi] = ['pub_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null, 'source' => 'openalex', 'rows' => $rows];
        }
        return $out;
    }

    /**
     * @param list<string> $dois
     * @return array<string, array|false|null> false = tidak dikenal Crossref, null = gagal
     */
    private function fromCrossref(array $dois): array
    {
        $mailto = (string) (getenv('CROSSREF_MAILTO') ?: (getenv('OPENALEX_MAILTO') ?: 'api@sangia.org'));
        $req = [];
        foreach ($dois as $d) {
            $req[$d] = ['url' => 'https://api.crossref.org/works/' . rawurlencode($d) . '?mailto=' . rawurlencode($mailto)];
        }
        $res = ParallelHttp::getJson($req, ParallelHttp::CROSSREF_CONCURRENCY, 15); // polite pool: 3 bersamaan
        $codes = ParallelHttp::$lastCodes;
        $out = [];
        foreach ($dois as $d) {
            $msg = $res[$d]['message'] ?? null;
            if (!is_array($msg)) {
                $out[$d] = ($codes[$d] ?? 0) === 404 ? false : null;
                continue;
            }
            $rows = [];
            foreach ((array) ($msg['author'] ?? []) as $pos => $a) {
                $name = trim(trim((string) ($a['given'] ?? '')) . ' ' . trim((string) ($a['family'] ?? '')));
                $author = ['position' => (int) $pos, 'name' => $name !== '' ? $name : trim((string) ($a['name'] ?? '')), 'orcid' => self::orcid((string) ($a['ORCID'] ?? ''))];
                foreach ((array) ($a['affiliation'] ?? []) as $af) {
                    $raw = trim((string) ($af['name'] ?? ''));
                    $ror = null;
                    foreach ((array) ($af['id'] ?? []) as $id) {
                        if (strtoupper((string) ($id['id-type'] ?? '')) === 'ROR') {
                            $ror = Ror::normalizeId((string) ($id['id'] ?? ''));
                        }
                    }
                    if ($raw !== '' || $ror !== null) {
                        $rows[] = $author + ['ror' => $ror, 'name_i' => $ror !== null ? $raw : '', 'country' => null, 'raw' => $ror === null ? $raw : null];
                    }
                }
            }
            $parts = $msg['published']['date-parts'][0] ?? $msg['issued']['date-parts'][0] ?? [];
            $date = isset($parts[0]) ? sprintf('%04d-%02d-%02d', (int) $parts[0], (int) ($parts[1] ?? 1), (int) ($parts[2] ?? 1)) : null;
            $out[$d] = ['pub_date' => $date, 'source' => 'crossref', 'rows' => $rows];
        }
        return $out;
    }

    // ── penyimpanan ─────────────────────────────────────────────────────────

    /**
     * Simpan afiliasi semua penulis satu DOI (menggantikan isi sebelumnya).
     * @return list<string> ORCID peneliti Sciecola yang tercocokkan di DOI ini
     */
    private function store(string $doi, array $w): array
    {
        $match = $this->matchAuthors($doi, $w['rows']);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM ' . AffiliationSchema::AFFIL . ' WHERE doi = ?')->execute([$doi]);
            $ins = $this->pdo->prepare(
                'INSERT INTO ' . AffiliationSchema::AFFIL . ' (doi, author_position, author_name, orcid, institution_id, ror_id, raw_name, country, source)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($w['rows'] as $r) {
                $inst = null;
                if ($r['ror'] !== null) {
                    $inst = $this->registry->forRor($r['ror'], $r['name_i'], $r['country']);
                } elseif (($r['raw'] ?? $r['name_i']) !== '') {
                    $inst = $this->registry->byName((string) ($r['raw'] ?? $r['name_i']), $r['country']);
                }
                $ins->execute([
                    $doi, $r['position'], mb_substr($r['name'], 0, 255) ?: null, $match[$r['position']] ?? null, $inst,
                    $r['ror'], $r['raw'] !== null ? mb_substr($r['raw'], 0, 500) : (mb_substr($r['name_i'], 0, 500) ?: null),
                    $r['country'], $w['source'],
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->mark($doi, $w['rows'] !== [] ? 'ok' : 'empty', $w['source'], $w['pub_date']);
        return array_values(array_unique(array_filter($match)));
    }

    /**
     * Posisi penulis → ORCID peneliti Sciecola. ORCID dari sumber dulu; sisanya dicocokkan nama
     * dengan penulis tertaut di publication_authors (urutan penulis sama didahulukan).
     * @return array<int,string>
     */
    private function matchAuthors(string $doi, array $rows): array
    {
        $authors = [];
        foreach ($rows as $r) {
            $authors[$r['position']] ??= ['name' => $r['name'], 'orcid' => $r['orcid']];
        }
        $st = $this->pdo->prepare(
            'SELECT pa.orcid, pa.sequence, COALESCE(r.name, pa.name) AS name FROM publication_authors pa
             JOIN researchers r ON r.orcid = pa.orcid WHERE pa.doi = ? AND pa.orcid IS NOT NULL'
        );
        $st->execute([$doi]);
        $linked = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $linked[(string) $l['orcid']] = $l;
        }
        $known = $this->pdo->prepare('SELECT 1 FROM researchers WHERE orcid = ?');
        $out = [];
        foreach ($authors as $pos => $a) {
            if ($a['orcid'] === null) {
                continue;
            }
            if (isset($linked[$a['orcid']])) {
                $out[$pos] = $a['orcid'];
                unset($linked[$a['orcid']]);
                continue;
            }
            $known->execute([$a['orcid']]);
            if ($known->fetchColumn()) {
                $out[$pos] = $a['orcid'];
            }
        }
        foreach ($linked as $orcid => $l) {
            $tokens = ResearchStore::nameTokens((string) $l['name']);
            $best = null;
            $bestScore = 0;
            foreach ($authors as $pos => $a) {
                if (isset($out[$pos]) || ($a['orcid'] !== null && $a['orcid'] !== $orcid)) {
                    continue;
                }
                $score = count(array_intersect($tokens, ResearchStore::nameTokens($a['name']))) * 2
                    + ((int) $l['sequence'] === $pos + 1 ? 1 : 0);
                if ($score >= 2 && $score > $bestScore) {
                    $best = $pos;
                    $bestScore = $score;
                }
            }
            if ($best !== null) {
                $out[$best] = (string) $orcid;
            }
        }
        return $out;
    }

    private function mark(string $doi, string $status, ?string $source, ?string $date): void
    {
        $this->pdo->prepare('DELETE FROM ' . AffiliationSchema::LOOKUPS . ' WHERE doi = ?')->execute([$doi]);
        $this->pdo->prepare('INSERT INTO ' . AffiliationSchema::LOOKUPS . ' (doi, status, source, pub_date, checked_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$doi, $status, $source, $date, date('Y-m-d H:i:s')]);
    }

    private static function pendingWhere(): string
    {
        return 'NOT EXISTS (SELECT 1 FROM ' . AffiliationSchema::LOOKUPS . ' l
                                WHERE l.doi = p.doi AND (l.status = \'ok\' OR l.checked_at > ?))';
    }

    private static function retryCutoff(): string
    {
        return date('Y-m-d H:i:s', time() - self::RETRY_DAYS * 86400);
    }

    private static function orcid(string $raw): ?string
    {
        return preg_match('/(\d{4}-\d{4}-\d{4}-\d{3}[\dX])/i', $raw, $m) ? strtoupper($m[1]) : null;
    }

    private static function country(string $raw): ?string
    {
        $raw = strtoupper(trim($raw));
        return preg_match('/^[A-Z]{2}$/', $raw) ? $raw : null;
    }
}
