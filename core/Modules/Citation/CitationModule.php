<?php
declare(strict_types=1);

namespace Sangia\Core\Modules\Citation;

use Sangia\Api\Config\Config;
use Sangia\Api\Harvest\SemanticScholarPause;
use Sangia\Core\Shared\ApiClients\ParallelHttp;

/**
 * Citation Module — kutipan masuk (paper yang mengutip) dan referensi keluar satu DOI,
 * dari banyak sumber, dengan deduplikasi. Dipakai GET /api/v1/citation/doi (halaman artikel).
 *
 * Sumber kutipan masuk:
 *   1. OpenCitations (COCI)   — open, DOI-based
 *   2. Semantic Scholar       — comprehensive, needs API key for full rate limits
 *   3. OpenAlex               — 250M+ works, year-by-year breakdown
 *   4. PubMed                 — biomedical focus, PMC cited-by
 *   5. Crossref               — citation count only (no citing-paper list)
 * Sumber referensi keluar: Crossref (daftar reference), OpenAlex (referenced_works),
 * OpenCitations, Semantic Scholar.
 *
 * Semua panggilan dijalankan bersamaan per putaran (ParallelHttp, curl_multi):
 *   putaran 1: Crossref, OpenAlex, OpenCitations (kutipan+referensi), Semantic Scholar
 *              (kutipan+referensi), PubMed esearch
 *   putaran 2: daftar pengutip OpenAlex, DOI referensi OpenAlex, PubMed elink
 *   putaran 3: ringkasan PubMed
 * Dulu kelima sumber dipanggil berurutan (hingga ±120 detik per DOI).
 *
 * Semantic Scholar (kunci SEMANTIC_SCHOLAR_API_KEY = 1 permintaan/detik, kumulatif di semua
 * endpoint): kutipan di putaran 1, referensi di putaran 2, halaman berikutnya di loop — setiap
 * permintaan mengambil giliran di antrean bersama SemanticScholarPause::slot() (lintas proses,
 * juga dengan harvester). Giliran untuk putaran 1/2 ditunggu paling lama S2_SLOT_WAIT detik agar
 * halaman artikel tidak tertahan; bila lewat, Semantic Scholar dilewati (status 'busy').
 * Jeda bersama (writable/semanticscholar_pause.json): selama dijeda sumber ini dilewati;
 * 429/403 → berhenti dan jeda. Status dilaporkan di 'semantic_scholar_status'.
 *
 * Tanpa cache: Sangia Sciecola yang menyimpan hasilnya ke database ('raw_data' tetap disertakan).
 * Untuk banyak DOI sekaligus (jumlah kutipan + referensi + pengutip), pakai
 * POST /api/v1/citation/batch (CitationBatchModule).
 */
class CitationModule
{
    private const LIMIT_DEFAULT = 100;
    /** Batas waktu memaginasi pengutip pada mode semua (limit = 0). */
    private const FULL_BUDGET   = 45.0;
    /** Lama maksimal menunggu giliran Semantic Scholar untuk putaran 1 & 2 (detik). */
    private const S2_SLOT_WAIT  = 3.0;
    private const OPENALEX      = 'https://api.openalex.org';
    private const OPENCITATIONS = 'https://opencitations.net/index/coci/api/v1';
    private const S2            = 'https://api.semanticscholar.org/graph/v1';
    private const PUBMED        = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils';
    private const CROSSREF      = 'https://api.crossref.org/works/';

    /**
     * @param int $limit pengutip per sumber; 0 = semua (OpenAlex & Semantic Scholar dipaginasi
     *                   sampai habis atau batas waktu FULL_BUDGET; sisanya lewat
     *                   openalex_next_cursor → GET /api/v1/citation/citing)
     */
    public function getCitations(string $doi, int $limit = self::LIMIT_DEFAULT): array
    {
        $doi = ParallelHttp::cleanDoi($doi);
        if ($doi === '') {
            http_response_code(400);
            return ['status' => 'error', 'code' => 400, 'message' => 'doi is required (must start with 10.)'];
        }
        $all    = $limit <= 0;
        $limit  = $all ? 0 : min(200, $limit);
        $oaPage = $all ? 200 : $limit;
        $s2Page = $all ? 1000 : $limit;
        $deadline = microtime(true) + self::FULL_BUDGET;
        $mailto = ParallelHttp::openAlexAuth();
        $s2Key  = (string) Config::get('SEMANTIC_SCHOLAR_API_KEY', '');
        $s2H    = $s2Key !== '' ? ["x-api-key: $s2Key"] : [];
        $pmKey  = (string) Config::get('PUBMED_API_KEY', '');
        $pmKey  = $pmKey !== '' ? '&api_key=' . urlencode($pmKey) : '';
        $enc    = urlencode($doi);
        $s2CitUrl = fn (int $offset) => self::S2 . '/paper/DOI:' . $enc . "/citations?offset=$offset&limit=$s2Page&fields=title,year,externalIds,citationCount,authors";

        // Semantic Scholar: lewati selama dijeda; satu permintaan per detik; 429/403 → jeda & berhenti.
        $s2Until  = SemanticScholarPause::until();
        $s2On     = $s2Until === null;
        $s2Status = $s2On ? 'ok' : 'paused';
        // giliran di antrean bersama; tidak dapat giliran → lewati Semantic Scholar di permintaan ini
        $s2Slot   = static function (float $until) use (&$s2On, &$s2Status): bool {
            if (SemanticScholarPause::slot($until)) {
                return true;
            }
            $s2On = false;
            if ($s2Status === 'ok') {
                $s2Status = SemanticScholarPause::until() !== null ? 'paused' : 'busy';
            }
            return false;
        };
        $s2Check  = static function (string $key) use (&$s2On, &$s2Status, &$s2Until): void {
            $code = ParallelHttp::$lastCodes[$key] ?? 0;
            if ($code === 429 || $code === 403) {
                $s2Until  = SemanticScholarPause::pause($code, ParallelHttp::$lastRetryAfter[$key] ?? 0);
                $s2On     = false;
                $s2Status = $code === 403 ? 'key_rejected' : 'rate_limited';
            }
        };

        // ── putaran 1 ────────────────────────────────────────────────────────
        $req1 = [
            'crossref'  => ['url' => self::CROSSREF . $enc . '?' . ParallelHttp::crossrefMailto()],
            'openalex'  => ['url' => self::OPENALEX . '/works/' . urlencode("https://doi.org/$doi") . '?' . $mailto],
            'oc_cit'    => ['url' => self::OPENCITATIONS . '/citations/' . $enc . '?format=json'],
            'oc_ref'    => ['url' => self::OPENCITATIONS . '/references/' . $enc . '?format=json'],
            'pm_search' => ['url' => self::PUBMED . '/esearch.fcgi?db=pubmed&retmode=json&term=' . urlencode($doi . '[doi]') . $pmKey],
        ];
        if ($s2On && $s2Slot(microtime(true) + self::S2_SLOT_WAIT)) {
            $req1['s2_cit'] = ['url' => $s2CitUrl(0), 'headers' => $s2H];
        }
        $r1 = ParallelHttp::getJson($req1, 8, 20);
        if (isset($req1['s2_cit'])) {
            $s2Check('s2_cit');
        }

        $meta = $this->metadataFromCrossref($r1['crossref'] ?? null, $doi);
        $oa   = $r1['openalex'] ?? [];
        $oaId = !empty($oa['id']) ? self::oaId((string) $oa['id']) : null;
        $pmid = $r1['pm_search']['esearchresult']['idlist'][0] ?? null;

        // ── putaran 2: halaman pertama pengutip OpenAlex, semua referensi OpenAlex, PubMed ──
        $req2 = [];
        if ($oaId && (int) ($oa['cited_by_count'] ?? 0) > 0) {
            $req2['oa_cit'] = ['url' => self::oaCitingUrl($oaId, $oaPage, $all ? '*' : null, $mailto)];
        }
        $oaRefIds = array_map([self::class, 'oaId'], (array) ($oa['referenced_works'] ?? []));
        foreach (array_chunk($oaRefIds, 100) as $i => $chunk) {
            $req2['oa_ref_' . $i] = ['url' => self::OPENALEX . '/works?filter=openalex:' . implode('|', $chunk)
                . '&per-page=100&select=id,doi,title,publication_year&' . $mailto];
        }
        if ($pmid) {
            $req2['pm_link'] = ['url' => self::PUBMED . '/elink.fcgi?dbfrom=pubmed&db=pubmed&linkname=pubmed_pubmed_citedin&retmode=json&id=' . urlencode((string) $pmid) . $pmKey];
        }
        if ($s2On && $s2Slot(microtime(true) + self::S2_SLOT_WAIT)) {
            // referensi Semantic Scholar di putaran 2 (giliran berikutnya di antrean)
            $req2['s2_ref'] = ['url' => self::S2 . '/paper/DOI:' . $enc . '/references?limit=1000&fields=title,year,externalIds', 'headers' => $s2H];
        }
        $r2 = ParallelHttp::getJson($req2, 8, 20);
        if (isset($req2['s2_ref'])) {
            $s2Check('s2_ref');
        }

        // ── putaran 3: ringkasan PubMed (200 per permintaan, bersamaan) ──────────
        $pmIds = [];
        foreach ((array) ($r2['pm_link']['linksets'][0]['linksetdbs'] ?? []) as $ls) {
            if (($ls['linkname'] ?? '') === 'pubmed_pubmed_citedin') {
                $pmIds = (array) ($ls['links'] ?? []);
                if (!$all) $pmIds = array_slice($pmIds, 0, $limit);
                break;
            }
        }
        $pmReq = [];
        foreach (array_chunk($pmIds, 200) as $i => $chunk) {
            $pmReq['s' . $i] = ['url' => self::PUBMED . '/esummary.fcgi?db=pubmed&retmode=json&id=' . urlencode(implode(',', $chunk)) . $pmKey];
        }
        $pmSum = ['result' => []];
        foreach (ParallelHttp::getJson($pmReq, 4, 20) as $part) {
            $pmSum['result'] += (array) ($part['result'] ?? []);
        }

        $oaCiting = $this->parseOaWorks($r2['oa_cit'] ?? null, 'citing');
        $s2Citing = $this->parseS2Citations($r1['s2_cit'] ?? null);

        // ── halaman berikutnya (mode semua): OpenAlex (cursor) & Semantic Scholar (offset) ──
        $oaNext = $all ? self::nextCursor($r2['oa_cit'] ?? null) : null;
        $s2Next = $all && $s2On ? (isset($r1['s2_cit']['next']) ? (int) $r1['s2_cit']['next'] : null) : null;
        // halaman Semantic Scholar yang diketahui masih ada tetapi terhenti karena jeda (429/403)
        $s2Cut  = $all && !$s2On && isset($r1['s2_cit']['next']);
        while (($oaNext !== null || $s2Next !== null) && microtime(true) < $deadline) {
            $req = [];
            if ($oaNext !== null) $req['oa'] = ['url' => self::oaCitingUrl((string) $oaId, 200, $oaNext, $mailto)];
            if ($s2Next !== null) {
                if ($s2Slot($deadline)) {
                    $req['s2'] = ['url' => $s2CitUrl($s2Next), 'headers' => $s2H];
                } else {
                    $s2Next = null;
                    $s2Cut  = true;
                    if ($req === []) {
                        break;
                    }
                }
            }
            $rn = ParallelHttp::getJson($req, 2, 20);
            if (isset($req['s2'])) {
                $s2Check('s2');
                if (!$s2On) {
                    $s2Next = null;
                    $s2Cut  = true;
                    unset($req['s2']);
                }
            }
            if (isset($req['oa'])) {
                if (is_array($rn['oa'])) {
                    $page = $this->parseOaWorks($rn['oa'], 'citing');
                    $oaCiting = array_merge($oaCiting, $page);
                    $oaNext = $page !== [] ? self::nextCursor($rn['oa']) : null;
                } else {
                    break; // OpenAlex gagal: kembalikan cursor terakhir agar bisa dilanjutkan
                }
            }
            if (isset($req['s2'])) {
                $page = is_array($rn['s2']) ? $this->parseS2Citations($rn['s2']) : [];
                $s2Citing = array_merge($s2Citing, $page);
                $s2Next = $page !== [] && isset($rn['s2']['next']) ? (int) $rn['s2']['next'] : null;
            }
        }

        $raw = [
            'opencitations'    => $this->parseOcCitations($r1['oc_cit'] ?? null, $limit),
            'semantic_scholar' => $s2Citing,
            'openalex'         => $oaCiting,
            'pubmed'           => $this->parsePubmed($pmIds, $pmSum),
        ];

        $crossrefCount = (int) ($meta['is_referenced_by'] ?? 0);
        $counts = [
            'opencitations'    => count($raw['opencitations']),
            'semantic_scholar' => count($raw['semantic_scholar']),
            // jumlah total OpenAlex (bukan hanya yang dikembalikan halaman ini)
            'openalex'         => max(count($raw['openalex']), (int) ($oa['cited_by_count'] ?? 0)),
            'pubmed'           => count($raw['pubmed']),
            'crossref'         => $crossrefCount,
        ];
        $counts['best'] = max(array_values($counts));

        $consolidated = $this->consolidate($raw);

        $oaRefs = [];
        foreach (array_keys($req2) as $k) {
            if (str_starts_with($k, 'oa_ref_')) {
                $oaRefs = array_merge($oaRefs, $this->parseOaWorks($r2[$k] ?? null, 'cited'));
            }
        }
        $references = $this->consolidateRefs([
            'crossref'         => $this->parseCrossrefRefs($r1['crossref'] ?? null),
            'openalex'         => $oaRefs,
            'opencitations'    => $this->parseOcRefs($r1['oc_ref'] ?? null),
            'semantic_scholar' => $this->parseS2Refs($r2['s2_ref'] ?? null),
        ]);

        // Tanpa metadata Crossref dan tanpa satu pun sitasi dari semua sumber, kita tidak bisa
        // membedakan "DOI tidak ada" dari "semua sumber gagal dihubungi" — laporkan sebagai
        // error, bukan "success" berisi nol.
        if (($meta['title'] ?? '') === '' && empty($oa['id']) && $counts['best'] === 0 && $consolidated === [] && $references === []) {
            return [
                'status'  => 'error',
                'code'    => 404,
                'message' => "No metadata or citations found for DOI $doi (not registered, or all citation sources unreachable)",
            ];
        }

        return [
            'status'            => 'success',
            'doi'               => $doi,
            'article_metadata'  => $meta,
            'citation_counts'   => $counts,
            'counts_by_year'    => self::countsByYear($oa),
            'consolidated'      => $consolidated,
            'total_unique'      => count($consolidated),
            'references'        => $references,
            'references_count'  => max(count($references), (int) ($meta['references_count'] ?? 0), count((array) ($oa['referenced_works'] ?? []))),
            'openalex_id'       => $oaId,
            // mode semua: null = pengutip OpenAlex lengkap; selain itu lanjutkan lewat /citation/citing
            'openalex_next_cursor' => $oaNext,
            'complete'          => $all ? ($oaNext === null && $s2Next === null && !$s2Cut) : null,
            // ok | paused (dijeda) | busy (antrean penuh, dilewati) | rate_limited (429) | key_rejected (403)
            'semantic_scholar_status' => $s2Status,
            'semantic_scholar_paused_until' => $s2Until !== null ? date('c', $s2Until) : null,
            'per_source'        => $raw,
            'api_version'       => 'v2.2-parallel',
            'data_source'       => 'external_apis',
            'raw_data'          => [
                'doi'        => $doi,
                'metadata'   => $meta,
                'counts'     => $counts,
                'fetched_at' => date('c'),
            ],
        ];
    }

    // ── Pengurai ──────────────────────────────────────────────────────────────

    private function metadataFromCrossref(?array $data, string $doi): array
    {
        $msg = $data['message'] ?? null;
        if (!is_array($msg)) {
            return ['doi' => $doi];
        }
        return [
            'title'            => $msg['title'][0] ?? '',
            'authors'          => array_map(
                fn ($a) => trim(($a['given'] ?? '') . ' ' . ($a['family'] ?? '')),
                $msg['author'] ?? []
            ),
            'publication_year' => (int) ($msg['published']['date-parts'][0][0] ?? 0) ?: null,
            'journal'          => $msg['container-title'][0] ?? null,
            'issn'             => $msg['ISSN'][0] ?? $msg['issn-type'][0]['value'] ?? null,
            'volume'           => $msg['volume'] ?? null,
            'issue'            => $msg['issue'] ?? null,
            'pages'            => $msg['page'] ?? null,
            'abstract'         => strip_tags($msg['abstract'] ?? ''),
            'publisher'        => $msg['publisher'] ?? null,
            'type'             => $msg['type'] ?? null,
            'is_referenced_by' => (int) ($msg['is-referenced-by-count'] ?? 0),
            'references_count' => (int) ($msg['references-count'] ?? $msg['reference-count'] ?? 0),
        ];
    }

    private function parseOcCitations(?array $data, int $limit): array
    {
        if (!is_array($data)) return [];
        $rows = array_map(fn ($c) => [
            'citing_doi' => self::stripOc((string) ($c['citing'] ?? '')),
            'cited_doi'  => self::stripOc((string) ($c['cited'] ?? '')),
            'creation'   => $c['creation'] ?? null,
            'timespan'   => $c['timespan'] ?? null,
            'source'     => 'opencitations',
        ], array_values(array_filter($data, 'is_array')));
        return $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
    }

    private function parseOcRefs(?array $data): array
    {
        if (!is_array($data)) return [];
        $out = [];
        foreach ($data as $r) {
            if (is_array($r) && ($d = ParallelHttp::cleanDoi(self::stripOc((string) ($r['cited'] ?? '')))) !== '') {
                $out[] = ['doi' => $d];
            }
        }
        return $out;
    }

    private function parseS2Citations(?array $data): array
    {
        return array_map(fn ($item) => [
            'citing_doi'     => $item['citingPaper']['externalIds']['DOI'] ?? null,
            'title'          => $item['citingPaper']['title'] ?? null,
            'year'           => (int) ($item['citingPaper']['year'] ?? 0) ?: null,
            'citation_count' => (int) ($item['citingPaper']['citationCount'] ?? 0),
            'authors'        => array_column($item['citingPaper']['authors'] ?? [], 'name'),
            'source'         => 'semantic_scholar',
        ], array_values(array_filter((array) ($data['data'] ?? []), 'is_array')));
    }

    private function parseS2Refs(?array $data): array
    {
        $out = [];
        foreach ((array) ($data['data'] ?? []) as $item) {
            $d = ParallelHttp::cleanDoi($item['citedPaper']['externalIds']['DOI'] ?? '');
            if ($d !== '') {
                $out[] = ['doi' => $d, 'title' => $item['citedPaper']['title'] ?? null, 'year' => (int) ($item['citedPaper']['year'] ?? 0) ?: null];
            }
        }
        return $out;
    }

    private function parseCrossrefRefs(?array $data): array
    {
        $out = [];
        foreach ((array) ($data['message']['reference'] ?? []) as $r) {
            $d = ParallelHttp::cleanDoi($r['DOI'] ?? '');
            if ($d !== '') {
                $out[] = ['doi' => $d, 'title' => $r['article-title'] ?? null, 'year' => (int) ($r['year'] ?? 0) ?: null];
            }
        }
        return $out;
    }

    /** Daftar works OpenAlex → kutipan masuk ('citing') atau referensi ('cited'). */
    private function parseOaWorks(?array $data, string $as): array
    {
        $out = [];
        foreach ((array) ($data['results'] ?? []) as $w) {
            $d = ParallelHttp::cleanDoi($w['doi'] ?? '');
            if ($as === 'cited') {
                if ($d !== '') {
                    $out[] = ['doi' => $d, 'title' => $w['title'] ?? null, 'year' => (int) ($w['publication_year'] ?? 0) ?: null];
                }
                continue;
            }
            $out[] = [
                'citing_doi'     => $d,
                'title'          => $w['title'] ?? null,
                'year'           => (int) ($w['publication_year'] ?? 0) ?: null,
                'citation_count' => (int) ($w['cited_by_count'] ?? 0),
                'authors'        => array_values(array_filter(array_map(
                    static fn ($a) => $a['author']['display_name'] ?? null,
                    (array) ($w['authorships'] ?? [])
                ))),
                'source'         => 'openalex',
            ];
        }
        return $out;
    }

    private function parsePubmed(array $ids, ?array $data): array
    {
        $result = (array) ($data['result'] ?? []);
        $out = [];
        foreach ($ids as $id) {
            $item = $result[(string) $id] ?? [];
            if (!is_array($item) || $item === []) continue;
            $doi = null;
            foreach ((array) ($item['articleids'] ?? []) as $aid) {
                if (($aid['idtype'] ?? '') === 'doi') {
                    $doi = $aid['value'] ?? null;
                    break;
                }
            }
            $out[] = [
                'citing_doi' => $doi,
                'pmid'       => (string) $id,
                'title'      => $item['title'] ?? null,
                'year'       => (int) substr((string) ($item['pubdate'] ?? ''), 0, 4) ?: null,
                'authors'    => array_column((array) ($item['authors'] ?? []), 'name'),
                'source'     => 'pubmed',
            ];
        }
        return $out;
    }

    // ── Konsolidasi ───────────────────────────────────────────────────────────

    /**
     * Merges all source lists into a deduplicated array keyed by DOI.
     * Items without a DOI are included per source but not deduplicated.
     * Each entry carries a 'sources' array listing every source that found it.
     */
    private function consolidate(array $raw): array
    {
        $byDoi = [];
        $noDoi = [];

        foreach ($raw as $source => $items) {
            foreach ($items as $item) {
                $doi = ParallelHttp::cleanDoi($item['citing_doi'] ?? '');
                if ($doi === '') {
                    $noDoi[] = array_merge($item, ['sources' => [$source]]);
                    continue;
                }
                if (isset($byDoi[$doi])) {
                    if (!in_array($source, $byDoi[$doi]['sources'], true)) {
                        $byDoi[$doi]['sources'][] = $source;
                    }
                    foreach (['title', 'year', 'authors', 'citation_count'] as $f) {
                        if (empty($byDoi[$doi][$f]) && !empty($item[$f])) {
                            $byDoi[$doi][$f] = $item[$f];
                        }
                    }
                } else {
                    $byDoi[$doi] = [
                        'doi'            => $doi,
                        'title'          => $item['title'] ?? null,
                        'year'           => $item['year'] ?? null,
                        'authors'        => $item['authors'] ?? [],
                        'citation_count' => $item['citation_count'] ?? null,
                        'sources'        => [$source],
                    ];
                }
            }
        }

        $merged = array_values($byDoi);
        usort($merged, function ($a, $b) {
            $sc = count($b['sources']) - count($a['sources']);
            if ($sc !== 0) return $sc;
            return (int) ($b['year'] ?? 0) - (int) ($a['year'] ?? 0);
        });

        return array_merge($merged, $noDoi);
    }

    /** Referensi keluar dari beberapa sumber, satu entri per DOI. */
    private function consolidateRefs(array $bySource): array
    {
        $out = [];
        foreach ($bySource as $source => $items) {
            foreach ($items as $r) {
                $d = $r['doi'];
                if (!isset($out[$d])) {
                    $out[$d] = ['doi' => $d, 'title' => $r['title'] ?? null, 'year' => $r['year'] ?? null, 'sources' => []];
                }
                $out[$d]['sources'][] = $source;
                $out[$d]['title'] ??= $r['title'] ?? null;
                $out[$d]['year']  ??= $r['year'] ?? null;
            }
        }
        foreach ($out as &$r) {
            $r['sources'] = array_values(array_unique($r['sources']));
        }
        return array_values($out);
    }

    /** {tahun: jumlah} dari counts_by_year OpenAlex. */
    public static function countsByYear(array $oaWork): array
    {
        $out = [];
        foreach ((array) ($oaWork['counts_by_year'] ?? []) as $c) {
            if (isset($c['year'])) {
                $out[(string) (int) $c['year']] = (int) ($c['cited_by_count'] ?? 0);
            }
        }
        ksort($out);
        return $out;
    }

    private static function oaCitingUrl(string $wid, int $perPage, ?string $cursor, string $mailto): string
    {
        return self::OPENALEX . '/works?filter=cites:' . $wid . '&per-page=' . $perPage
            . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : '&sort=publication_year:desc')
            . '&select=id,doi,title,publication_year,authorships,cited_by_count&' . $mailto;
    }

    private static function nextCursor(?array $data): ?string
    {
        $c = $data['meta']['next_cursor'] ?? null;
        return is_string($c) && $c !== '' && ($data['results'] ?? []) !== [] ? $c : null;
    }

    /** https://openalex.org/W123 → W123 */
    public static function oaId(string $id): string
    {
        return (string) preg_replace('#^https?://openalex\.org/#i', '', trim($id));
    }

    private static function stripOc(string $id): string
    {
        // COCI menulis "coci>10.x/…" pada sebagian versi; buang awalan sumbernya
        return (string) preg_replace('/^[a-z]+>/', '', $id);
    }
}
