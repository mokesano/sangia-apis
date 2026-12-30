<?php
declare(strict_types=1);

namespace Sangia\Core\Modules\Citation;

use Sangia\Core\Shared\ApiClients\ParallelHttp;

/**
 * Citation Batch Module — POST /api/v1/citation/batch
 *
 * Jumlah kutipan, referensi keluar, dan daftar pengutip untuk sampai 50 DOI sekaligus,
 * tanpa batas jumlah: semua referensi diresolusi, dan pengutip dikembalikan per halaman
 * (200 per halaman OpenAlex) dengan citing_next_cursor untuk halaman berikutnya
 * (GET /api/v1/citation/citing, getCiting()) sampai lengkap.
 * Dipakai perayap latar Sangia Sciecola (cron aplikasi) untuk setiap artikel di databasenya.
 * Hanya OpenAlex dan Crossref, dengan permintaan gabungan:
 *   putaran 1 (bersamaan):
 *     - OpenAlex  GET /works?filter=doi:A|B|…            id, cited_by_count, counts_by_year,
 *                                                         referenced_works (≤50 DOI, 1 permintaan)
 *     - Crossref  GET /works?filter=doi:A,doi:B,…        is-referenced-by-count, reference
 *                                                         (≤50 DOI, 1 permintaan)
 *   putaran 2 (bersamaan, maks. 8 koneksi):
 *     - OpenAlex  GET /works?filter=openalex:W1|W2|…     DOI referensi OpenAlex (100 per permintaan,
 *                                                         semua referensi)
 *     - OpenAlex  GET /works?filter=cites:W…&cursor=*    halaman pertama pengutip per karya (200)
 *
 * Daftar pengutip lengkap dari semua sumber (OpenCitations, Semantic Scholar, PubMed) tetap
 * lewat GET /api/v1/citation/doi saat halaman artikel dibuka.
 * Tanpa cache: hasil langsung dikembalikan; Sciecola yang menyimpannya ke database.
 */
class CitationBatchModule
{
    public const MAX_DOIS        = 50;
    public const PAGE            = 200;  // per-page maksimum OpenAlex
    public const MAX_PAGES       = 25;   // halaman pengutip per panggilan getCiting() (5.000 karya)
    private const OPENALEX       = 'https://api.openalex.org';
    private const CROSSREF       = 'https://api.crossref.org/works';

    /**
     * @param list<string> $dois
     * @param array{references?:bool,citing?:bool} $opts
     */
    public function getBatch(array $dois, array $opts = []): array
    {
        $wantRefs   = (bool) ($opts['references'] ?? true);
        $wantCiting = (bool) ($opts['citing'] ?? true);
        $t0 = microtime(true);

        $clean = [];
        $invalid = [];
        foreach ($dois as $d) {
            $c = is_string($d) ? ParallelHttp::cleanDoi($d) : '';
            if ($c === '' || strlen($c) > 300 || str_contains($c, '|') || str_contains($c, ',')) {
                $invalid[] = $d;
                continue;
            }
            $clean[$c] = true;
        }
        $clean = array_slice(array_keys($clean), 0, self::MAX_DOIS);
        if ($clean === []) {
            return ['status' => 'error', 'code' => 400, 'message' => 'dois must contain 1–' . self::MAX_DOIS . ' valid DOIs (10.xxxx/…)'];
        }
        $mailto = ParallelHttp::openAlexAuth();

        // ── putaran 1 ────────────────────────────────────────────────────────
        $crSelect = $wantRefs ? 'DOI,is-referenced-by-count,reference,references-count' : 'DOI,is-referenced-by-count';
        $r1 = ParallelHttp::getJson([
            'oa' => ['url' => self::OPENALEX . '/works?filter=doi:' . implode('|', array_map('rawurlencode', $clean))
                . '&per-page=' . self::MAX_DOIS . '&select=id,doi,cited_by_count,counts_by_year,referenced_works,title,publication_year&' . $mailto],
            'cr' => ['url' => self::CROSSREF . '?filter=' . implode(',', array_map(static fn ($d) => 'doi:' . rawurlencode($d), $clean))
                . '&rows=' . self::MAX_DOIS . '&select=' . $crSelect . '&' . ParallelHttp::crossrefMailto(), 'timeout' => 30],
        ], 2, 30);

        $oaCode = ParallelHttp::$lastCodes['oa'] ?? 0;
        // OpenAlex menolak karena jatah/kunci: jangan diulang per DOI (menghabiskan jatah lagi), dan
        // jangan kirim hasil setengah (Crossref saja) — pemanggil mencoba lagi nanti.
        if (!is_array($r1['oa']) && in_array($oaCode, [401, 403, 429], true)) {
            return ParallelHttp::upstreamError('OpenAlex', 'oa');
        }
        // Satu DOI yang tidak diterima sumber (400) menggagalkan seluruh permintaan gabungan:
        // ulangi per DOI, bersamaan, supaya DOI lain tetap terambil.
        $retryOa = !is_array($r1['oa']) && $oaCode === 400;
        if ($retryOa || !is_array($r1['cr'])) {
            $single = [];
            foreach ($clean as $i => $d) {
                if ($retryOa) {
                    $single['oa_' . $i] = ['url' => self::OPENALEX . '/works/' . rawurlencode('https://doi.org/' . $d)
                        . '?select=id,doi,cited_by_count,counts_by_year,referenced_works,title,publication_year&' . $mailto];
                }
                if (!is_array($r1['cr'])) {
                    $single['cr_' . $i] = ['url' => self::CROSSREF . '/' . rawurlencode($d) . '?' . ParallelHttp::crossrefMailto()];
                }
            }
            // OpenAlex boleh 8 bersamaan; bila ada permintaan Crossref, batasi ke polite pool (3)
            $hasCr = !is_array($r1['cr']);
            $rs = ParallelHttp::getJson($single, $hasCr ? ParallelHttp::CROSSREF_CONCURRENCY : 8, 20);
            if ($retryOa) {
                $res = [];
                foreach ($clean as $i => $_) {
                    if (is_array($rs['oa_' . $i] ?? null) && !empty($rs['oa_' . $i]['id'])) $res[] = $rs['oa_' . $i];
                }
                $r1['oa'] = $res !== [] ? ['results' => $res] : null;
            }
            if (!is_array($r1['cr'])) {
                $res = [];
                foreach ($clean as $i => $_) {
                    if (is_array($rs['cr_' . $i]['message'] ?? null)) $res[] = $rs['cr_' . $i]['message'];
                }
                $r1['cr'] = $res !== [] ? ['message' => ['items' => $res]] : null;
            }
        }

        $sources = [
            'openalex' => is_array($r1['oa']) ? 'ok' : 'unavailable',
            'crossref' => is_array($r1['cr']) ? 'ok' : 'unavailable',
        ];
        $oaByDoi = [];
        foreach ((array) ($r1['oa']['results'] ?? []) as $w) {
            $d = ParallelHttp::cleanDoi($w['doi'] ?? '');
            if ($d !== '') {
                $oaByDoi[$d] = $w;
            }
        }
        $crByDoi = [];
        foreach ((array) ($r1['cr']['message']['items'] ?? []) as $it) {
            $d = ParallelHttp::cleanDoi($it['DOI'] ?? '');
            if ($d !== '') {
                $crByDoi[$d] = $it;
            }
        }

        if ($sources['openalex'] !== 'ok' && $sources['crossref'] !== 'ok') {
            return ['status' => 'error', 'code' => 502, 'message' => 'OpenAlex and Crossref could not be reached', 'upstream_status' => $oaCode];
        }

        // ── putaran 2 ────────────────────────────────────────────────────────
        $req2 = [];
        $refIdsByDoi = [];
        if ($wantRefs) {
            $allRefIds = [];
            foreach ($oaByDoi as $d => $w) {
                $ids = array_map([CitationModule::class, 'oaId'], (array) ($w['referenced_works'] ?? []));
                $refIdsByDoi[$d] = $ids;
                foreach ($ids as $id) {
                    $allRefIds[$id] = true;
                }
            }
            foreach (array_chunk(array_keys($allRefIds), 100) as $i => $chunk) {
                $req2['ref_' . $i] = ['url' => self::OPENALEX . '/works?filter=openalex:' . implode('|', $chunk)
                    . '&per-page=100&select=id,doi,title,publication_year&' . $mailto];
            }
        }
        if ($wantCiting) {
            foreach ($oaByDoi as $d => $w) {
                if ((int) ($w['cited_by_count'] ?? 0) > 0 && !empty($w['id'])) {
                    $req2['cit_' . md5($d)] = ['url' => self::citingUrl(CitationModule::oaId((string) $w['id']), '*', $mailto)];
                }
            }
        }
        $r2 = ParallelHttp::getJson($req2, 8, 25);

        $wToRef = [];
        foreach ($req2 as $k => $_) {
            if (!str_starts_with($k, 'ref_')) continue;
            foreach ((array) ($r2[$k]['results'] ?? []) as $w) {
                $wToRef[CitationModule::oaId((string) ($w['id'] ?? ''))] = [
                    'doi'   => ParallelHttp::cleanDoi($w['doi'] ?? ''),
                    'title' => $w['title'] ?? null,
                    'year'  => (int) ($w['publication_year'] ?? 0) ?: null,
                ];
            }
        }

        // ── susun hasil per DOI ──────────────────────────────────────────────
        $items = [];
        foreach ($clean as $d) {
            $oa = $oaByDoi[$d] ?? null;
            $cr = $crByDoi[$d] ?? null;
            $oaCount = $oa !== null ? (int) ($oa['cited_by_count'] ?? 0) : null;
            $crCount = $cr !== null ? (int) ($cr['is-referenced-by-count'] ?? 0) : null;
            $counts = array_filter(['openalex' => $oaCount, 'crossref' => $crCount], static fn ($v) => $v !== null);

            $item = [
                'doi'            => $d,
                'found'          => $oa !== null || $cr !== null,
                'openalex_id'    => $oa ? CitationModule::oaId((string) ($oa['id'] ?? '')) : null,
                'title'          => $oa['title'] ?? null,
                'year'           => isset($oa['publication_year']) ? (int) $oa['publication_year'] : null,
                'citation_counts' => $counts + ['best' => $counts === [] ? 0 : max($counts)],
                'counts_by_year' => $oa ? CitationModule::countsByYear($oa) : [],
            ];

            if ($wantRefs) {
                $refs = [];
                foreach ((array) ($cr['reference'] ?? []) as $r) {
                    $rd = ParallelHttp::cleanDoi($r['DOI'] ?? '');
                    if ($rd !== '' && $rd !== $d) {
                        $refs[$rd] = ['doi' => $rd, 'title' => $r['article-title'] ?? null, 'year' => (int) ($r['year'] ?? 0) ?: null, 'sources' => ['crossref']];
                    }
                }
                foreach ($refIdsByDoi[$d] ?? [] as $wid) {
                    $ref = $wToRef[$wid] ?? null;
                    if ($ref === null || $ref['doi'] === '' || $ref['doi'] === $d) continue;
                    if (isset($refs[$ref['doi']])) {
                        $refs[$ref['doi']]['sources'][] = 'openalex';
                        $refs[$ref['doi']]['title'] ??= $ref['title'];
                        $refs[$ref['doi']]['year']  ??= $ref['year'];
                    } else {
                        $refs[$ref['doi']] = $ref + ['sources' => ['openalex']];
                    }
                }
                $item['references']       = array_values($refs);
                $item['references_count'] = max(
                    count($refs),
                    (int) ($cr['references-count'] ?? 0),
                    count($refIdsByDoi[$d] ?? [])
                );
            }

            if ($wantCiting) {
                $citing = [];
                foreach ((array) ($r2['cit_' . md5($d)]['results'] ?? []) as $w) {
                    $cd = ParallelHttp::cleanDoi($w['doi'] ?? '');
                    if ($cd === '' || $cd === $d) continue;
                    $citing[$cd] = ['doi' => $cd, 'title' => $w['title'] ?? null, 'year' => (int) ($w['publication_year'] ?? 0) ?: null, 'sources' => ['openalex']];
                }
                $next = $r2['cit_' . md5($d)]['meta']['next_cursor'] ?? null;
                $item['citing']             = array_values($citing);
                $item['citing_total']       = (int) ($oaCount ?? 0);
                // halaman berikutnya: GET /api/v1/citation/citing?doi=…&cursor=…
                $item['citing_next_cursor'] = is_string($next) && $next !== '' && count($citing) > 0 ? $next : null;
            }
            $items[] = $item;
        }

        return [
            'status'      => 'success',
            'count'       => count($items),
            'items'       => $items,
            'invalid'     => $invalid,
            'sources'     => $sources,
            'elapsed_ms'  => (int) round((microtime(true) - $t0) * 1000),
            'api_version' => 'v1.1-batch',
            'data_source' => 'external_apis',
            'fetched_at'  => date('c'),
        ];
    }

    /**
     * Halaman lanjutan pengutip satu DOI dari OpenAlex (cursor), sampai $pages halaman
     * berurutan (200 per halaman). GET /api/v1/citation/citing.
     */
    public function getCiting(string $doi, ?string $openalexId = null, string $cursor = '*', int $pages = 5): array
    {
        $doi = ParallelHttp::cleanDoi($doi);
        if ($doi === '') {
            return ['status' => 'error', 'code' => 400, 'message' => 'doi is required (10.xxxx/…)'];
        }
        $pages  = max(1, min(self::MAX_PAGES, $pages));
        $cursor = $cursor !== '' ? $cursor : '*';
        $mailto = ParallelHttp::openAlexAuth();
        $t0 = microtime(true);

        $wid = $openalexId ? CitationModule::oaId($openalexId) : '';
        $total = null;
        if (!preg_match('/^W\d+$/', $wid)) {
            $w = ParallelHttp::getJson(['w' => ['url' => self::OPENALEX . '/works/' . rawurlencode('https://doi.org/' . $doi)
                . '?select=id,cited_by_count&' . $mailto]], 1, 20)['w'] ?? null;
            if (!is_array($w) || empty($w['id'])) {
                // Hanya 404 yang berarti "tidak dikenal"; 429/401/0 = coba lagi nanti (kursor tetap)
                return (ParallelHttp::$lastCodes['w'] ?? 0) === 404 || is_array($w)
                    ? ['status' => 'error', 'code' => 404, 'message' => "DOI $doi not found in OpenAlex"]
                    : ParallelHttp::upstreamError('OpenAlex', 'w');
            }
            $wid = CitationModule::oaId((string) $w['id']);
            $total = (int) ($w['cited_by_count'] ?? 0);
        }

        $items = [];
        $next = $cursor;
        for ($p = 0; $p < $pages && $next !== null; $p++) {
            $r = ParallelHttp::getJson(['p' => ['url' => self::citingUrl($wid, $next, $mailto)]], 1, 25)['p'] ?? null;
            if (!is_array($r)) {
                if ($p === 0) {
                    return ParallelHttp::upstreamError('OpenAlex', 'p');
                }
                break; // halaman yang sudah terambil tetap dikembalikan; lanjut dari $next nanti
            }
            $total ??= (int) ($r['meta']['count'] ?? 0);
            $results = (array) ($r['results'] ?? []);
            foreach ($results as $w) {
                $cd = ParallelHttp::cleanDoi($w['doi'] ?? '');
                if ($cd !== '' && $cd !== $doi) {
                    $items[$cd] = ['doi' => $cd, 'title' => $w['title'] ?? null, 'year' => (int) ($w['publication_year'] ?? 0) ?: null, 'sources' => ['openalex']];
                }
            }
            $nc = $r['meta']['next_cursor'] ?? null;
            $next = is_string($nc) && $nc !== '' && $results !== [] ? $nc : null;
        }

        return [
            'status'      => 'success',
            'doi'         => $doi,
            'openalex_id' => $wid,
            'total'       => (int) $total,
            'count'       => count($items),
            'items'       => array_values($items),
            'next_cursor' => $next,
            'complete'    => $next === null,
            'elapsed_ms'  => (int) round((microtime(true) - $t0) * 1000),
            'data_source' => 'openalex',
        ];
    }

    private static function citingUrl(string $wid, string $cursor, string $mailto): string
    {
        return self::OPENALEX . '/works?filter=cites:' . $wid . '&per-page=' . self::PAGE
            . '&cursor=' . rawurlencode($cursor) . '&select=id,doi,title,publication_year&' . $mailto;
    }
}
