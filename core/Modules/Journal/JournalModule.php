<?php
declare(strict_types=1);

namespace Sangia\Core\Modules\Journal;

use Sangia\Core\Shared\ApiClients\ParallelHttp;

/**
 * Journal Module — metrik jurnal dari Scopus Serial Title API.
 *
 * Tanpa cache: Sangia Sciecola yang menyimpan hasilnya (respons memuat 'raw_data').
 *
 * KUARTIL SCOPUS BERBASIS SUBJEK — mengikuti cara api/scopus/journal-checker.php (Sciecola):
 *   - Setiap jurnal punya satu atau lebih kategori subjek (entry.subject-area: '$' nama,
 *     '@code' kode ASJC, '@abbrev' singkatan bidang).
 *   - Peringkat per subjek ada di view CITESCORE: citeScoreYearInfoList.citeScoreYearInfo[]
 *     (per tahun, '@status' Complete / In-Progress) → citeScoreInformationList[0].citeScoreInfo[]
 *     → citeScoreSubjectRank[] { subjectCode, rank, percentile }.
 *   - Kuartil subjek dari persentil CiteScore: ≥75 Q1, ≥50 Q2, ≥25 Q3, selain itu Q4.
 *   - metrics.quartile = kuartil TERBAIK di antara subjeknya (konvensi Scopus), disertai
 *     subjek asalnya (best_subject) dan tahunnya; daftar lengkap ada di metrics.subject_areas.
 * Dulu modul ini mengisi kuartil dari '@abbrevName' (atribut yang tidak ada di respons
 * Scopus), sehingga kuartil selalu kosong.
 *
 * Dua view diminta bersamaan: CITESCORE (peringkat per subjek) dan STANDARD (SJR/SNIP per
 * tahun, cakupan, penerbit); hasilnya digabung. Dulu ENHANCED dipakai untuk bagian kedua, tetapi
 * kunci Scopus kita tidak berhak atas view itu (selalu HTTP 401) — STANDARD memuat field yang sama
 * yang dibaca parse() (SJRList, SNIPList, dc:publisher, subject-area, cakupan), dan view ini yang
 * dipakai scopus.sangia.org (journal-checker) dengan kunci yang sama.
 * Jurnal yang tidak ada di Scopus (404 dari view mana pun) dilaporkan 404, bukan "kunci ditolak",
 * walaupun view lain menjawab 401 — agar pemanggil (Sciecola) menandainya not_found.
 */
class JournalModule
{
    private const API_BASE = 'https://api.elsevier.com/content/serial/title';
    private const TIMEOUT  = 20;

    private string $apiKey;

    public function __construct()
    {
        $this->apiKey = $_ENV['SCOPUS_API_KEY'] ?? getenv('SCOPUS_API_KEY') ?: '';
    }

    public function getMetrics(string $issn, bool $refresh = false): array
    {
        $issn = preg_replace('/[^0-9X]/', '', strtoupper($issn));
        if (strlen($issn) !== 8) {
            return $this->error(400, 'Invalid ISSN format. Expected 8 digits (e.g. 1234-5678).');
        }
        $issnFormatted = substr($issn, 0, 4) . '-' . substr($issn, 4);

        if (empty($this->apiKey)) {
            return $this->error(503, 'Scopus API key not configured');
        }

        $headers = ['X-ELS-APIKey: ' . $this->apiKey];
        $res = ParallelHttp::getJson([
            'cs'  => ['url' => self::API_BASE . "/issn/$issn?view=CITESCORE", 'headers' => $headers],
            'std' => ['url' => self::API_BASE . "/issn/$issn?view=STANDARD", 'headers' => $headers],
        ], 2, self::TIMEOUT);

        $cs  = self::entry($res['cs'] ?? null);
        $enh = self::entry($res['std'] ?? null);
        if ($cs === [] && $enh === []) {
            $codes = array_values(array_filter([ParallelHttp::$lastCodes['cs'] ?? 0, ParallelHttp::$lastCodes['std'] ?? 0]));
            if (in_array(404, $codes, true)) {
                return $this->error(404, "Journal with ISSN $issnFormatted not found in Scopus");
            }
            if (in_array(401, $codes, true) || in_array(403, $codes, true)) {
                return $this->error(502, 'Scopus rejected the API key (HTTP ' . max($codes) . ')');
            }
            if (in_array(429, $codes, true)) {
                return $this->error(429, 'Scopus rate limit exceeded (HTTP 429)');
            }
            return $this->error(404, "Journal with ISSN $issnFormatted not found in Scopus");
        }

        $data = self::parse($enh ?: $cs, $cs ?: $enh, $issnFormatted);

        return array_merge(
            ['status' => 'success', 'api_version' => 'v2.2-subject-quartiles'],
            $data,
            [
                'cache_info' => ['from_cache' => false],
                'raw_data'   => ['issn' => $issnFormatted, 'metrics' => $data, 'fetched_at' => date('c')],
            ]
        );
    }

    /** entry[0] dari serial-metadata-response; [] bila kosong / tidak ditemukan. */
    private static function entry($data): array
    {
        $e = is_array($data) ? ($data['serial-metadata-response']['entry'][0] ?? []) : [];
        return (is_array($e) && !isset($e['error'])) ? $e : [];
    }

    /** Elemen JSON Scopus bisa berupa objek tunggal atau daftar: selalu jadikan daftar. */
    private static function listOf($v): array
    {
        if (!is_array($v) || $v === []) {
            return [];
        }
        return array_is_list($v) ? $v : [$v];
    }

    private static function num($v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    /** Persentil CiteScore → kuartil Scopus. */
    public static function quartileFromPercentile(?float $p): ?string
    {
        if ($p === null) {
            return null;
        }
        return $p >= 75 ? 'Q1' : ($p >= 50 ? 'Q2' : ($p >= 25 ? 'Q3' : 'Q4'));
    }

    /** Nilai tahun terbaru dari daftar SJR/SNIP ({'@year','$'}). */
    private static function latestYearValue($list): array
    {
        $best = null;
        foreach (self::listOf($list) as $row) {
            if (!is_array($row) || !is_numeric($row['$'] ?? null)) {
                continue;
            }
            if ($best === null || (int) ($row['@year'] ?? 0) > (int) ($best['@year'] ?? 0)) {
                $best = $row;
            }
        }
        return [$best ? (float) $best['$'] : null, $best ? ((int) ($best['@year'] ?? 0) ?: null) : null];
    }

    /**
     * Peringkat per subjek dari tahun CiteScore terbaru yang berstatus Complete (bila tidak
     * ada, tahun terbaru apa pun). @return array{0: ?int, 1: array<string, array>}
     */
    private static function subjectRanks(array $cs): array
    {
        $years = self::listOf($cs['citeScoreYearInfoList']['citeScoreYearInfo'] ?? null);
        usort($years, static fn ($a, $b) => (int) ($b['@year'] ?? 0) <=> (int) ($a['@year'] ?? 0));
        $pick = null;
        foreach ($years as $y) {
            if (($y['@status'] ?? '') === 'Complete') { $pick = $y; break; }
        }
        $pick ??= $years[0] ?? null;
        if (!$pick) {
            return [null, []];
        }
        $infoList = self::listOf($pick['citeScoreInformationList'] ?? null);
        $infos = self::listOf($infoList[0]['citeScoreInfo'] ?? null);
        // Pilih baris docType "all" bila ada, selain itu baris pertama yang punya peringkat.
        usort($infos, static fn ($a, $b) => (int) (($b['docType'] ?? '') === 'all') <=> (int) (($a['docType'] ?? '') === 'all'));
        $ranks = [];
        foreach ($infos as $info) {
            foreach (self::listOf($info['citeScoreSubjectRank'] ?? null) as $r) {
                $code = (string) ($r['subjectCode'] ?? '');
                if ($code === '' || isset($ranks[$code])) {
                    continue;
                }
                $p = self::num($r['percentile'] ?? null);
                $ranks[$code] = [
                    'percentile' => $p,
                    'rank'       => is_numeric($r['rank'] ?? null) ? (int) $r['rank'] : null,
                    'total'      => is_numeric($r['totalJournals'] ?? null) ? (int) $r['totalJournals'] : null,
                    'name'       => $r['subjectName'] ?? null,
                ];
            }
            if ($ranks) {
                break;
            }
        }
        return [is_numeric($pick['@year'] ?? null) ? (int) $pick['@year'] : null, $ranks];
    }

    /** @param array $base entry view STANDARD (metadata), $cs entry view CITESCORE (peringkat) */
    public static function parse(array $base, array $cs, string $issn): array
    {
        [$rankYear, $ranks] = self::subjectRanks($cs);
        if (!$ranks && $cs !== $base) {
            [$rankYear, $ranks] = self::subjectRanks($base);
        }

        $subjects = [];
        $seen = [];
        foreach (self::listOf($base['subject-area'] ?? ($cs['subject-area'] ?? null)) as $area) {
            $code = (string) ($area['@code'] ?? '');
            $r = $ranks[$code] ?? null;
            $subjects[] = [
                'name'       => (string) ($area['$'] ?? ($r['name'] ?? $code)),
                'code'       => $code,
                'abbrev'     => $area['@abbrev'] ?? null,
                'quartile'   => self::quartileFromPercentile($r['percentile'] ?? null),
                'percentile' => $r['percentile'] ?? null,
                'rank'       => $r['rank'] ?? null,
                'total'      => $r['total'] ?? null,
                'year'       => $r ? $rankYear : null,
            ];
            $seen[$code] = true;
        }
        // peringkat untuk kode yang tidak tercantum di subject-area
        foreach ($ranks as $code => $r) {
            if (isset($seen[$code])) {
                continue;
            }
            $subjects[] = [
                'name' => (string) ($r['name'] ?? $code), 'code' => (string) $code, 'abbrev' => null,
                'quartile' => self::quartileFromPercentile($r['percentile']), 'percentile' => $r['percentile'],
                'rank' => $r['rank'], 'total' => $r['total'], 'year' => $rankYear,
            ];
        }
        usort($subjects, static fn ($a, $b) => [$a['quartile'] === null, $a['quartile'], -($a['percentile'] ?? 0)]
            <=> [$b['quartile'] === null, $b['quartile'], -($b['percentile'] ?? 0)]);
        $best = ($subjects[0]['quartile'] ?? null) ? $subjects[0] : null;

        $cl = $cs['citeScoreYearInfoList'] ?? ($base['citeScoreYearInfoList'] ?? []);
        [$sjr, $sjrYear]   = self::latestYearValue($base['SJRList']['SJR'] ?? ($cs['SJRList']['SJR'] ?? null));
        [$snip, $snipYear] = self::latestYearValue($base['SNIPList']['SNIP'] ?? ($cs['SNIPList']['SNIP'] ?? null));
        $get = static fn (string $k) => $base[$k] ?? ($cs[$k] ?? null);

        return [
            'journal' => [
                'title'            => (string) ($get('dc:title') ?? ''),
                'issn_print'       => $get('prism:issn') ?? $issn,
                'issn_electronic'  => $get('prism:eIssn'),
                'publisher'        => $get('dc:publisher'),
                'scopus_source_id' => $get('source-id'),
                // API serial-title tidak menyediakan negara penerbit.
                'country'          => null,
                'open_access'      => $get('openaccess'),
                'publication_type' => $get('prism:aggregationType') ?? 'Journal',
                'active'           => ($get('active-or-inactiveDtxt') ?? 'Active') === 'Active',
                'coverage_start'   => is_numeric($get('coverageStartYear')) ? (int) $get('coverageStartYear') : null,
                'coverage_end'     => is_numeric($get('coverageEndYear')) ? (int) $get('coverageEndYear') : null,
            ],
            'metrics' => [
                'citescore'              => self::num($cl['citeScoreCurrentMetric'] ?? null),
                'citescore_year'         => is_numeric($cl['citeScoreCurrentMetricYear'] ?? null) ? (int) $cl['citeScoreCurrentMetricYear'] : null,
                'citescore_tracker'      => self::num($cl['citeScoreTracker'] ?? null),
                'citescore_tracker_year' => is_numeric($cl['citeScoreTrackerYear'] ?? null) ? (int) $cl['citeScoreTrackerYear'] : null,
                'sjr'                    => $sjr,
                'sjr_year'               => $sjrYear,
                'snip'                   => $snip,
                'snip_year'              => $snipYear,
                // kuartil terbaik di antara subjek (null bila Scopus tidak memberi peringkat)
                'quartile'               => $best['quartile'] ?? null,
                'quartile_year'          => $best['year'] ?? null,
                'percentile'             => $best['percentile'] ?? null,
                'best_subject'           => $best ? ['name' => $best['name'], 'code' => $best['code']] : null,
                'subject_areas'          => $subjects,
            ],
        ];
    }

    private function error(int $code, string $message): array
    {
        http_response_code($code);
        return ['status' => 'error', 'code' => $code, 'message' => $message];
    }
}
