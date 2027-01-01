<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;
use Sangia\Core\Modules\Scopus\ScopusModule;
use Sangia\Core\Modules\Sinta\SintaModule;

/**
 * Researcher lookup — POST /api/v1/researcher/lookup/{scopus|sinta|researcherid}
 * Body: {"id": "<identifier>"}
 *
 * Dipanggil oleh Sciecola (api/wrapper/profile_lookup.php). Respons sukses berisi
 * 'profile' dengan nama-nama field yang sama seperti profil ORCID di Sciecola
 * (name, scopusId, univ, publications, citations, hIndex, recentPublications, …).
 *
 * - scopus       : didukung (Scopus Author API, butuh SCOPUS_API_KEY)
 * - sinta        : didukung (scraping halaman publik /authors/profile/{id}; id = SINTA ID angka)
 * - researcherid : belum didukung (501) — butuh akses Web of Science / Clarivate API
 */
class ResearcherController extends BaseController
{
    public function lookup(string $type): void
    {
        set_time_limit(45);

        $body = $this->jsonBody();
        $id   = $this->stringParam($body, 'id') ?: $this->stringParam($_GET, 'id');
        if ($id === '') {
            Response::json(['status' => 'error', 'code' => 400, 'message' => 'id is required'], 400);
        }

        if ($type === 'sinta') {
            $res = (new SintaModule())->getAuthor($id);
            if (($res['status'] ?? '') !== 'success') {
                Response::json($res);
            }
            Response::json([
                'status'      => 'success',
                'type'        => 'sinta',
                'id'          => $id,
                'profile'     => $this->profileFromSinta($id, $res),
                'data_source' => 'sinta',
                'raw_data'    => $res['raw_data'] ?? null,
            ]);
        }

        if ($type !== 'scopus') {
            Response::json([
                'status'  => 'error',
                'code'    => 501,
                'type'    => $type,
                'message' => "Researcher lookup by $type is not supported yet.",
            ], 501);
        }

        $res = (new ScopusModule())->getAuthor($id, 25);
        if (($res['status'] ?? '') !== 'success') {
            Response::json($res);
        }

        Response::json([
            'status'      => 'success',
            'type'        => 'scopus',
            'id'          => $id,
            'profile'     => $this->profileFromScopus($id, $res),
            'data_source' => $res['data_source'] ?? 'scopus',
            'raw_data'    => $res['raw_data'] ?? null,
        ]);
    }

    /**
     * Hasil lookup tanpa mengirim respons HTTP — dipakai harvester (src/Harvest/Tasks/ResearcherTask.php)
     * di dalam proses yang sama. Bentuk sama dengan respons POST /api/v1/researcher/lookup/{type}.
     */
    public function lookupData(string $type, string $id): array
    {
        if ($type === 'sinta') {
            $res = (new SintaModule())->getAuthor($id);
            return ($res['status'] ?? '') === 'success'
                ? ['status' => 'success', 'type' => 'sinta', 'id' => $id, 'profile' => $this->profileFromSinta($id, $res), 'data_source' => 'sinta']
                : $res;
        }
        if ($type !== 'scopus') {
            return ['status' => 'error', 'code' => 501, 'type' => $type, 'message' => "Researcher lookup by $type is not supported yet."];
        }
        $res = (new ScopusModule())->getAuthor($id, 25);
        return ($res['status'] ?? '') === 'success'
            ? ['status' => 'success', 'type' => 'scopus', 'id' => $id, 'profile' => $this->profileFromScopus($id, $res), 'data_source' => $res['data_source'] ?? 'scopus']
            : $res;
    }

    private function profileFromSinta(string $id, array $res): array
    {
        $a    = $res['author'] ?? [];
        $pubs = $res['publications'] ?? [];
        [$publicationTrend, $citationTrend, $first] = $this->trends($pubs, 'citations');

        $recent = [];
        foreach (array_slice($pubs, 0, 10) as $i => $p) {
            $recent[] = [
                'id'        => $i + 1,
                'title'     => $p['title'] ?? '',
                'journal'   => $p['journal'] ?? '',
                'year'      => (int) ($p['year'] ?? 0),
                'doi'       => $p['doi'] ?? null,
                'citations' => (int) ($p['citations'] ?? 0),
                'type'      => $p['quartile'] ?? null,
                'sdgs'      => [],
                'authors'   => [],
            ];
        }

        // Angka utama: Scopus bila tersedia, jika tidak Google Scholar.
        $pick = static function (array $row): int {
            foreach (['scopus', 'scholar', 'wos'] as $k) {
                if (isset($row[$k]) && $row[$k] !== null && (int) $row[$k] > 0) return (int) $row[$k];
            }
            return 0;
        };

        $dept = trim((string) ($a['department'] ?? ''));
        $univ = trim((string) ($a['affiliation'] ?? ''));

        return [
            'name'               => (string) ($a['name'] ?? ''),
            'orcid'              => null,
            'scopusId'           => null,
            'sintaId'            => $id,
            'researcherId'       => null,
            'univ'               => $univ . ($dept !== '' ? " — $dept" : ''),
            'publications'       => $pick($a['articles'] ?? []),
            'citations'          => $pick($a['citations'] ?? []),
            'hIndex'             => $pick($a['h_index'] ?? []),
            'i10Index'           => $pick($a['i10_index'] ?? []),
            'firstPublication'   => $first ?? 0,
            'yearsActive'        => $first ? "$first - Sekarang" : 'N/A',
            'publicationTrend'   => $publicationTrend,
            'citationTrend'      => $citationTrend,
            'recentPublications' => $recent,
            'sdgFocus'           => [],
            'researchAreas'      => $a['subjects'] ?? [],
            'sinta'              => [
                'score'      => $a['sinta_score'] ?? null,
                'articles'   => $a['articles'] ?? null,
                'citations'  => $a['citations'] ?? null,
                'cited_docs' => $a['cited_docs'] ?? null,
                'h_index'    => $a['h_index'] ?? null,
                'i10_index'  => $a['i10_index'] ?? null,
                'g_index'    => $a['g_index'] ?? null,
            ],
            'socialLinks'        => [
                'sinta' => $a['profile_url'] ?? ('https://sinta.kemdiktisaintek.go.id/authors/profile/' . rawurlencode($id)),
            ],
        ];
    }

    /** @return array{0: list<array>, 1: list<array>, 2: ?int} */
    private function trends(array $pubs, string $citeKey): array
    {
        $yearCounts = [];
        $yearCites  = [];
        $first      = null;
        foreach ($pubs as $p) {
            $y = (int) ($p['year'] ?? 0);
            if ($y < 1900) continue;
            $yearCounts[$y] = ($yearCounts[$y] ?? 0) + 1;
            $yearCites[$y]  = ($yearCites[$y] ?? 0) + (int) ($p[$citeKey] ?? 0);
            $first = $first === null ? $y : min($first, $y);
        }
        ksort($yearCounts);
        ksort($yearCites);
        $pt = [];
        foreach ($yearCounts as $y => $c) $pt[] = ['year' => (string) $y, 'count' => $c];
        $ct = [];
        foreach ($yearCites as $y => $c) $ct[] = ['year' => (string) $y, 'citations' => $c];
        return [$pt, $ct, $first];
    }

    private function profileFromScopus(string $id, array $res): array
    {
        $author = $res['author'] ?? [];
        $pubs   = $res['publications'] ?? [];

        $yearCounts = [];
        $yearCites  = [];
        $first      = null;
        foreach ($pubs as $p) {
            $y = (int) ($p['year'] ?? 0);
            if ($y < 1900) continue;
            $yearCounts[$y] = ($yearCounts[$y] ?? 0) + 1;
            $yearCites[$y]  = ($yearCites[$y] ?? 0) + (int) ($p['cited_by_count'] ?? 0);
            $first = $first === null ? $y : min($first, $y);
        }
        ksort($yearCounts);
        ksort($yearCites);

        $publicationTrend = [];
        foreach ($yearCounts as $y => $c) {
            $publicationTrend[] = ['year' => (string) $y, 'count' => $c];
        }
        $citationTrend = [];
        foreach ($yearCites as $y => $c) {
            $citationTrend[] = ['year' => (string) $y, 'citations' => $c];
        }

        $recent = [];
        foreach (array_slice($pubs, 0, 10) as $i => $p) {
            $recent[] = [
                'id'        => $i + 1,
                'title'     => $p['title'] ?? '',
                'journal'   => $p['journal'] ?? '',
                'year'      => (int) ($p['year'] ?? 0),
                'doi'       => $p['doi'] ?? null,
                'citations' => (int) ($p['cited_by_count'] ?? 0),
                'type'      => $p['document_type'] ?? null,
                'sdgs'      => [],
                'authors'   => array_values(array_filter(array_map('trim', explode(',', (string) ($p['authors_string'] ?? ''))))),
            ];
        }

        $name = trim((string) ($author['full_name'] ?? '')) ?: (string) ($author['display_name'] ?? '');

        return [
            'name'               => $name,
            'orcid'              => $author['orcid'] ?? null,
            'scopusId'           => $id,
            'researcherId'       => null,
            'univ'               => $author['affiliation'] ?? '',
            'publications'       => (int) ($author['document_count'] ?? count($pubs)),
            'citations'          => (int) ($author['citation_count'] ?? 0),
            'hIndex'             => (int) ($author['h_index'] ?? 0),
            'firstPublication'   => $first ?? 0,
            'yearsActive'        => $first ? "$first - Sekarang" : 'N/A',
            'publicationTrend'   => $publicationTrend,
            'citationTrend'      => $citationTrend,
            'recentPublications' => $recent,
            'sdgFocus'           => [],
            'socialLinks'        => [
                'scopus' => 'https://www.scopus.com/authid/detail.uri?authorId=' . rawurlencode($id),
                'orcid'  => !empty($author['orcid']) ? 'https://orcid.org/' . $author['orcid'] : null,
            ],
        ];
    }
}
