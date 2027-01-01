<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use RuntimeException;
use Sangia\Api\Config\Config;
use Sangia\Core\Shared\ApiClients\ParallelHttp;

/**
 * Pengambil data ORCID + Crossref + abstrak untuk harvester.
 *
 * Isi dan bentuk keluarannya mengikuti mesin SDG Sciecola (sdgs-mapper/api/sdgs/
 * SDG_Classification_API.php: handleOrcidInitRequest, handleOrcidBatchRequest,
 * fetchOrcidWorkDetail, fetchDoiData, fetchAbstractMultiSource, extract*), sehingga
 * personal_info dan karya yang disimpan dibaca Sciecola dengan cara yang sama.
 * Bedanya: permintaan dijalankan paralel (ParallelHttp) dan tanpa cache berkas.
 */
final class OrcidSource
{
    private const ORCID = 'https://pub.orcid.org/v3.0/';
    private const JSON  = ['Accept: application/json'];

    /**
     * Profil + daftar karya (stub) satu ORCID.
     * @return array{personal_info:array, stubs:list<array>, total_works:int}
     */
    public static function init(string $orcid): array
    {
        $base = self::ORCID . $orcid;
        $res = ParallelHttp::getJson([
            'person'      => ['url' => "$base/person", 'headers' => self::JSON, 'timeout' => 15],
            'employments' => ['url' => "$base/employments", 'headers' => self::JSON, 'timeout' => 10],
            'educations'  => ['url' => "$base/educations", 'headers' => self::JSON, 'timeout' => 10],
            'works'       => ['url' => "$base/works", 'headers' => self::JSON, 'timeout' => 25],
        ], 4, 25);
        $codes = ParallelHttp::$lastCodes;

        if ($res['works'] === null) {
            $code = (int) ($codes['works'] ?? 0);
            throw new RuntimeException($code === 404 ? "ORCID $orcid tidak ditemukan (404)" : "ORCID works tidak terjangkau (HTTP $code)");
        }
        $person = $res['person'] ?? [];
        $emp    = $res['employments'] ?? [];
        $edu    = $res['educations'] ?? [];

        $stubs = [];
        foreach ((array) ($res['works']['group'] ?? []) as $group) {
            $summary = $group['work-summary'][0] ?? null;
            if (!is_array($summary)) {
                continue;
            }
            $title = (string) ($summary['title']['title']['value'] ?? '');
            if ($title === '') {
                continue;
            }
            $stubs[] = [
                'index'    => count($stubs),
                'title'    => $title,
                'doi'      => self::doiOf($summary),
                'put_code' => isset($summary['put-code']) ? (string) $summary['put-code'] : null,
            ];
        }

        $name = self::name($person);
        return [
            'personal_info' => [
                'name'              => $name ?: 'Peneliti ' . $orcid,
                'institutions'      => self::institutions($person, $emp),
                'orcid'             => $orcid,
                'bio'               => isset($person['biography']['content']) ? trim((string) $person['biography']['content']) : null,
                'emails'            => array_values(array_filter(array_map(static fn ($e) => $e['email'] ?? null, (array) ($person['emails']['email'] ?? [])))),
                'keywords'          => array_values(array_filter(array_map(static fn ($k) => $k['content'] ?? null, (array) ($person['keywords']['keyword'] ?? [])))),
                'external_ids'      => array_map(static fn ($x) => [
                    'type'  => $x['external-id-type'] ?? null,
                    'value' => $x['external-id-value'] ?? null,
                    'url'   => $x['external-id-url']['value'] ?? null,
                ], (array) ($person['external-identifiers']['external-identifier'] ?? [])),
                'researcher_urls'   => array_map(static fn ($u) => [
                    'name' => $u['url-name'] ?? null,
                    'url'  => $u['url']['value'] ?? null,
                ], (array) ($person['researcher-urls']['researcher-url'] ?? [])),
                'affiliations'      => self::affiliations($emp, 'employment-summary', true),
                'education_history' => self::affiliations($edu, 'education-summary', false),
                'data_source'       => $person !== [] ? 'ORCID API' : 'Fallback',
            ],
            'stubs'       => $stubs,
            'total_works' => count($stubs),
        ];
    }

    /**
     * Melengkapi stub karya: detail ORCID (put-code) + Crossref, lalu abstrak dari
     * OpenAlex / Semantic Scholar bila Crossref tidak punya. ORCID & Crossref dijalankan sebagai dua
     * kelompok: ORCID 8 bersamaan, Crossref ParallelHttp::CROSSREF_CONCURRENCY (polite pool: 3) dengan
     * mailto — dulu keduanya satu kelompok 8 bersamaan sehingga Crossref sering menjawab 429.
     * @param list<array> $stubs
     * @return list<array> karya dengan title, doi, put_code, abstract, contributors, journal, volume,
     *                     issue, pages, year, keywords, work_type, url, publisher, cited_by_count
     */
    public static function enrich(string $orcid, array $stubs): array
    {
        $orcidReq = [];
        $crReq = [];
        $crMail = ParallelHttp::crossrefMailto();
        foreach ($stubs as $i => $s) {
            if ($orcid !== '' && !empty($s['put_code']) && ctype_digit((string) $s['put_code'])) {
                $orcidReq["w$i"] = ['url' => self::ORCID . $orcid . '/work/' . $s['put_code'], 'headers' => self::JSON, 'timeout' => 12];
            }
            $doi = ParallelHttp::cleanDoi($s['doi'] ?? null);
            if ($doi !== '') {
                $crReq["c$i"] = ['url' => 'https://api.crossref.org/works/' . rawurlencode($doi) . '?' . $crMail, 'headers' => self::JSON, 'timeout' => 15];
            }
        }
        $res = ($orcidReq !== [] ? ParallelHttp::getJson($orcidReq, 8, 15) : [])
             + ($crReq !== [] ? ParallelHttp::getJson($crReq, ParallelHttp::CROSSREF_CONCURRENCY, 15) : []);

        $works = [];
        $needAbstract = [];
        foreach ($stubs as $i => $s) {
            $w = [
                'title' => (string) ($s['title'] ?? ''), 'doi' => $s['doi'] ?? null, 'put_code' => $s['put_code'] ?? null,
                'abstract' => '', 'contributors' => [], 'journal' => '', 'volume' => '', 'issue' => '', 'pages' => '',
                'year' => null, 'keywords' => [], 'work_type' => '', 'url' => '',
            ];
            $d = $res["w$i"] ?? null;
            if (is_array($d)) {
                foreach ((array) ($d['contributors']['contributor'] ?? []) as $c) {
                    $n = $c['credit-name']['value'] ?? null;
                    if ($n) {
                        $w['contributors'][] = ['name' => $n, 'orcid' => $c['contributor-orcid']['path'] ?? null];
                    }
                }
                $w['journal']   = (string) ($d['journal-title']['value'] ?? '');
                $w['year']      = isset($d['publication-date']['year']['value']) ? (int) $d['publication-date']['year']['value'] : null;
                $w['keywords']  = array_values(array_filter(array_map(static fn ($k) => $k['content'] ?? null, (array) ($d['keywords']['keyword'] ?? []))));
                $w['work_type'] = (string) ($d['type'] ?? '');
                $w['url']       = (string) ($d['url']['value'] ?? '');
            }
            $m = $res["c$i"]['message'] ?? null;
            if (is_array($m)) {
                // karya tanpa stub ORCID (perluasan kutipan/referensi, karya Scopus): judul & jenis dari Crossref
                if ($w['title'] === '' && !empty($m['title'][0])) $w['title'] = trim((string) $m['title'][0]);
                if ($w['work_type'] === '' && !empty($m['type'])) $w['work_type'] = (string) $m['type'];
                $w['found'] = true;
                if (!empty($m['abstract'])) {
                    $w['abstract'] = trim(strip_tags((string) $m['abstract']));
                }
                if ($w['contributors'] === []) {
                    foreach ((array) ($m['author'] ?? []) as $a) {
                        $n = trim(($a['given'] ?? '') . ' ' . ($a['family'] ?? ''));
                        if ($n !== '') {
                            $w['contributors'][] = ['name' => $n, 'orcid' => $a['ORCID'] ?? null];
                        }
                    }
                }
                if ($w['journal'] === '' && !empty($m['container-title'][0])) $w['journal'] = (string) $m['container-title'][0];
                if ($w['volume'] === '' && !empty($m['volume'])) $w['volume'] = (string) $m['volume'];
                if ($w['issue'] === '' && !empty($m['issue']))   $w['issue'] = (string) $m['issue'];
                if ($w['pages'] === '' && !empty($m['page']))    $w['pages'] = (string) $m['page'];
                if (empty($w['year']) && !empty($m['published']['date-parts'][0][0])) $w['year'] = (int) $m['published']['date-parts'][0][0];
                if ($w['keywords'] === [] && !empty($m['subject'])) $w['keywords'] = array_values((array) $m['subject']);
                if (!empty($m['publisher'])) $w['publisher'] = (string) $m['publisher'];
                if (isset($m['is-referenced-by-count'])) $w['cited_by_count'] = (int) $m['is-referenced-by-count'];
            }
            if ($w['abstract'] === '' && ParallelHttp::cleanDoi($w['doi']) !== '') {
                $needAbstract[$i] = ParallelHttp::cleanDoi($w['doi']);
            }
            $works[$i] = $w;
        }

        foreach (self::abstracts($needAbstract) as $i => $abs) {
            $works[$i]['abstract'] = $abs;
        }
        return array_values($works);
    }

    /** Batas waktu pencarian abstrak di Semantic Scholar per pemanggilan (1 permintaan/detik). */
    private const S2_BUDGET = 15.0;

    /**
     * Abstrak cadangan: OpenAlex (indeks terbalik) lalu Semantic Scholar.
     * Semantic Scholar: dengan SEMANTIC_SCHOLAR_API_KEY (header x-api-key, sama seperti
     * CitationModule), satu permintaan sekaligus lewat antrean bersama SemanticScholarPause::slot()
     * (1 permintaan/detik kumulatif lintas proses & endpoint), paling lama S2_BUDGET detik per
     * pemanggilan. 429/403 → berhenti dan jeda (SemanticScholarPause);
     * DOI yang belum terambil tetap tanpa abstrak dan dicoba lagi pada panen berikutnya.
     * @param array<int,string> $dois
     * @return array<int,string>
     */
    private static function abstracts(array $dois): array
    {
        if ($dois === []) {
            return [];
        }
        $auth = ParallelHttp::openAlexAuth();
        $req = [];
        foreach ($dois as $i => $doi) {
            $req["o$i"] = ['url' => 'https://api.openalex.org/works/doi:' . rawurlencode($doi) . '?select=abstract_inverted_index&' . $auth, 'timeout' => 10];
        }
        $res = ParallelHttp::getJson($req, 8, 10);
        $out = [];
        $rest = [];
        foreach ($dois as $i => $doi) {
            $inv = $res["o$i"]['abstract_inverted_index'] ?? null;
            if (is_array($inv) && $inv !== []) {
                $words = [];
                foreach ($inv as $word => $positions) {
                    foreach ((array) $positions as $pos) {
                        $words[(int) $pos] = $word;
                    }
                }
                ksort($words);
                $out[$i] = implode(' ', $words);
            } else {
                $rest[$i] = $doi;
            }
        }
        if ($rest !== [] && SemanticScholarPause::until() === null) {
            $key = (string) Config::get('SEMANTIC_SCHOLAR_API_KEY', '');
            $headers = $key !== '' ? ["x-api-key: $key"] : [];
            $deadline = microtime(true) + self::S2_BUDGET;
            foreach ($rest as $i => $doi) {
                if (!SemanticScholarPause::slot($deadline, true)) { // polite: halaman artikel didahulukan
                    break; // dijeda, atau giliran berikutnya melewati batas waktu
                }
                $res = ParallelHttp::getJson(['s' => [
                    'url' => 'https://api.semanticscholar.org/graph/v1/paper/DOI:' . rawurlencode($doi) . '?fields=abstract',
                    'headers' => $headers, 'timeout' => 8,
                ]], 1, 8);
                $code = ParallelHttp::$lastCodes['s'] ?? 0;
                if ($code === 429 || $code === 403) {
                    SemanticScholarPause::pause($code, ParallelHttp::$lastRetryAfter['s'] ?? 0);
                    break;
                }
                if (!empty($res['s']['abstract'])) {
                    $out[$i] = (string) $res['s']['abstract'];
                }
            }
        }
        return $out;
    }

    private static function doiOf(array $summary): ?string
    {
        foreach ((array) ($summary['external-ids']['external-id'] ?? []) as $id) {
            if (strtolower((string) ($id['external-id-type'] ?? '')) === 'doi' && !empty($id['external-id-value'])) {
                return (string) $id['external-id-value'];
            }
        }
        return null;
    }

    private static function name(array $p): ?string
    {
        if (!empty($p['name']['credit-name']['value'])) {
            return (string) $p['name']['credit-name']['value'];
        }
        $n = trim(($p['name']['given-names']['value'] ?? '') . ' ' . ($p['name']['family-name']['value'] ?? ''));
        return $n !== '' ? $n : null;
    }

    /** @return list<string> institusi saat ini (tanpa tanggal selesai), atau semua bila tidak ada. */
    private static function institutions(array $person, array $emp): array
    {
        $current = [];
        $all = [];
        foreach ((array) ($emp['affiliation-group'] ?? []) as $g) {
            $s = $g['summaries'][0]['employment-summary'] ?? null;
            $org = is_array($s) ? trim((string) ($s['organization']['name'] ?? '')) : '';
            if (strlen($org) < 3) {
                continue;
            }
            $all[] = $org;
            if (empty($s['end-date'])) {
                $current[] = $org;
            }
        }
        $list = $current !== [] ? $current : $all;
        if ($list === []) {
            foreach ((array) ($person['employments']['employment-summary'] ?? []) as $e) {
                $n = trim((string) ($e['organization']['name'] ?? ''));
                if (strlen($n) > 2) $list[] = $n;
            }
        }
        return array_values(array_unique($list));
    }

    /** @return list<array> employment (dengan is_current) atau education */
    private static function affiliations(array $data, string $key, bool $employment): array
    {
        $out = [];
        foreach ((array) ($data['affiliation-group'] ?? []) as $g) {
            $s = $g['summaries'][0][$key] ?? null;
            if (!is_array($s)) {
                continue;
            }
            $org = trim((string) ($s['organization']['name'] ?? ''));
            if (strlen($org) < 2) {
                continue;
            }
            $addr = [
                'city'    => $s['organization']['address']['city'] ?? null,
                'region'  => $s['organization']['address']['region'] ?? null,
                'country' => $s['organization']['address']['country'] ?? null,
            ];
            $row = $employment
                ? ['type' => 'employment', 'organization' => $org, 'department' => $s['department-name'] ?? null, 'role' => $s['role-title'] ?? null]
                : ['organization' => $org, 'department' => $s['department-name'] ?? null, 'degree' => $s['role-title'] ?? null];
            $row['start_date'] = self::date($s['start-date'] ?? null);
            $row['end_date']   = self::date($s['end-date'] ?? null);
            if ($employment) {
                $row['is_current'] = empty($s['end-date']);
            }
            $row['address'] = $addr;
            $out[] = $row;
        }
        return $out;
    }

    private static function date(mixed $d): ?string
    {
        if (!is_array($d)) {
            return null;
        }
        $p = [];
        if (!empty($d['year']['value']))  $p[] = $d['year']['value'];
        if (!empty($d['month']['value'])) $p[] = str_pad((string) $d['month']['value'], 2, '0', STR_PAD_LEFT);
        if (!empty($d['day']['value']))   $p[] = str_pad((string) $d['day']['value'], 2, '0', STR_PAD_LEFT);
        return $p !== [] ? implode('-', $p) : null;
    }
}
