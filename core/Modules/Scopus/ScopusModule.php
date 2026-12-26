<?php
declare(strict_types=1);

namespace Sangia\Core\Modules\Scopus;

/**
 * Scopus Module — fetches author profile and publications.
 *
 * No result caching here. Sangia Sciecola owns all persistence:
 *   - pass $suppliedData to skip the Scopus cURL call entirely
 *   - response always includes 'raw_data' so Sangia Sciecola can save it to DB
 */
class ScopusModule
{
    private const API_BASE  = 'https://api.elsevier.com/content';
    private const MAX_COUNT = 25;
    private const TIMEOUT   = 15;

    private string $apiKey;

    public function __construct()
    {
        $this->apiKey = $_ENV['SCOPUS_API_KEY'] ?? getenv('SCOPUS_API_KEY') ?: '';
    }

    /**
     * @param string     $authorId      Scopus Author ID
     * @param int        $count         Max publications to return
     * @param bool       $refresh       Force re-fetch even if Sangia Sciecola supplied data
     * @param array|null $suppliedData  Author data already in Sangia Sciecola DB — skips cURL
     */
    public function getAuthor(
        string $authorId,
        int    $count        = 10,
        bool   $refresh      = false,
        ?array $suppliedData = null
    ): array {
        $authorId = trim($authorId);
        $count    = min(self::MAX_COUNT, max(1, $count));

        if (empty($authorId)) {
            return $this->error(400, 'authorid is required');
        }
        // Scopus Author ID selalu numerik; tolak nilai lain agar tidak menyisip ke query Elsevier.
        if (!preg_match('/^\d{5,15}$/', $authorId)) {
            return $this->error(400, 'Invalid Scopus Author ID (digits only)');
        }

        // Use supplied data from Sangia Sciecola DB (no external call needed)
        if (!$refresh && $suppliedData !== null) {
            return array_merge($suppliedData, [
                'data_source' => 'sangia_sciecola_db',
                'cache_info'  => ['from_cache' => true],
            ]);
        }

        // Fetch fresh from Scopus.
        // Catatan: dulu ada cadangan ke OpenAlex dengan ID "A{scopusId}", padahal ID OpenAlex
        // dan ID Scopus berbeda — hasilnya bisa penulis lain. Cadangan itu dihapus.
        if (empty($this->apiKey)) {
            return $this->error(503, 'Scopus API key not configured');
        }
        $author = $this->fetchAuthorProfile($authorId);
        if (empty($author)) {
            return $this->error(404, "Author '$authorId' not found in Scopus");
        }

        $publications = $this->fetchAuthorPublications($authorId, $count);

        $result = [
            'status'       => 'success',
            'author_id'    => $authorId,
            'author'       => $author,
            'publications' => $publications,
            'api_version'  => 'v6.0-modular',
            'data_source'  => $author['data_source'] ?? 'scopus',
            'cache_info'   => ['from_cache' => false],
            // Sangia Sciecola should save these fields to its DB
            'raw_data'     => [
                'author'       => $author,
                'publications' => $publications,
                'fetched_at'   => date('c'),
            ],
        ];

        return $result;
    }

    /**
     * Satu halaman semua karya penulis (Scopus Search AU-ID, terurut tanggal), untuk harvester
     * (src/Harvest/Tasks/ScopusWorksTask.php) yang menyimpan semua karya ber-DOI ke database.
     * @return array{status:string, total?:int, start?:int, items?:list<array{doi:?string,title:string,journal:string,year:int,cited_by_count:int,document_type:string}>, code?:int, message?:string}
     */
    public function searchAuthorWorks(string $authorId, int $start = 0, int $count = self::MAX_COUNT): array
    {
        if (!preg_match('/^\d{5,15}$/', $authorId)) {
            return $this->error(400, 'Invalid Scopus Author ID (digits only)');
        }
        if (empty($this->apiKey)) {
            return $this->error(503, 'Scopus API key not configured');
        }
        $count = min(self::MAX_COUNT, max(1, $count));
        $url = self::API_BASE . "/search/scopus?query=AU-ID($authorId)&start=" . max(0, $start) . "&count=$count&sort=coverDate&httpAccept=application%2Fjson"
            . '&field=eid,prism:doi,dc:title,prism:publicationName,prism:volume,prism:issueIdentifier,prism:pageRange,prism:coverDate,citedby-count,subtypeDescription';
        $code = 0;
        $data = $this->httpGet($url, ['X-ELS-APIKey: ' . $this->apiKey], $code);
        if ($data === []) {
            return $this->error(in_array($code, [401, 403], true) ? 502 : ($code === 429 ? 429 : ($code === 0 ? 504 : 404)), 'Scopus search HTTP ' . $code);
        }
        $sr = $data['search-results'] ?? [];
        $items = [];
        foreach ((array) ($sr['entry'] ?? []) as $e) {
            if (isset($e['error'])) {
                continue; // "Result set was empty"
            }
            $items[] = [
                'doi'            => $e['prism:doi'] ?? null,
                'title'          => (string) ($e['dc:title'] ?? ''),
                'journal'        => (string) ($e['prism:publicationName'] ?? ''),
                'volume'         => $e['prism:volume'] ?? null,
                'issue'          => $e['prism:issueIdentifier'] ?? null,
                'pages'          => $e['prism:pageRange'] ?? null,
                'year'           => (int) substr((string) ($e['prism:coverDate'] ?? '0'), 0, 4),
                'cited_by_count' => (int) ($e['citedby-count'] ?? 0),
                'document_type'  => (string) ($e['subtypeDescription'] ?? ''),
            ];
        }
        return ['status' => 'success', 'total' => (int) ($sr['opensearch:totalResults'] ?? 0), 'start' => max(0, $start), 'items' => $items];
    }

    // ── Private fetchers ──────────────────────────────────────────────────────

    private function fetchAuthorProfile(string $authorId): array
    {
        if (empty($this->apiKey)) return [];

        $url  = self::API_BASE . "/author/author_id/$authorId?httpAccept=application%2Fjson&view=ENHANCED";
        $data = $this->httpGet($url, ['X-ELS-APIKey: ' . $this->apiKey]);

        if (empty($data)) return [];

        $profile  = $data['author-retrieval-response'][0] ?? [];
        $coredata = $profile['coredata'] ?? [];
        $preferred = $profile['author-profile']['preferred-name'] ?? [];
        $affil    = $profile['author-profile']['affiliation-current']['affiliation'] ?? [];

        return [
            'author_id'      => $authorId,
            'first_name'     => $preferred['given-name'] ?? '',
            'last_name'      => $preferred['surname'] ?? '',
            'full_name'      => trim(($preferred['given-name'] ?? '') . ' ' . ($preferred['surname'] ?? '')),
            'display_name'   => $preferred['indexed-name'] ?? '',
            'affiliation'    => is_array($affil) ? ($affil['preferred-name']['$'] ?? '') : '',
            'h_index'        => (int) ($profile['h-index'] ?? 0),
            'document_count' => (int) ($coredata['document-count'] ?? 0),
            'citation_count' => (int) ($coredata['citation-count'] ?? 0),
            'cited_by_count' => (int) ($coredata['cited-by-count'] ?? 0),
            'orcid'          => $coredata['orcid'] ?? null,
            'scopus_id'      => $authorId,
            'data_source'    => 'scopus',
        ];
    }

    private function fetchAuthorPublications(string $authorId, int $count): array
    {
        if (empty($this->apiKey)) return [];

        $url  = self::API_BASE . "/search/scopus?query=AU-ID($authorId)&count=$count&sort=coverDate&httpAccept=application%2Fjson&field=eid,doi,dc:title,prism:publicationName,prism:volume,prism:issueIdentifier,prism:pageRange,prism:coverDate,citedby-count,dc:creator,prism:doi,subtypeDescription,openaccess";
        $data = $this->httpGet($url, ['X-ELS-APIKey: ' . $this->apiKey]);

        $entries = $data['search-results']['entry'] ?? [];
        if (empty($entries)) return [];

        return array_map(function ($entry) {
            return [
                'eid'            => $entry['eid'] ?? '',
                'doi'            => $entry['prism:doi'] ?? $entry['doi'] ?? null,
                'title'          => $entry['dc:title'] ?? '',
                'journal'        => $entry['prism:publicationName'] ?? '',
                'volume'         => $entry['prism:volume'] ?? null,
                'issue'          => $entry['prism:issueIdentifier'] ?? null,
                'pages'          => $entry['prism:pageRange'] ?? null,
                'year'           => (int) substr($entry['prism:coverDate'] ?? '0', 0, 4),
                'cover_date'     => $entry['prism:coverDate'] ?? null,
                'cited_by_count' => (int) ($entry['citedby-count'] ?? 0),
                'authors_string' => $entry['dc:creator'] ?? '',
                'document_type'  => $entry['subtypeDescription'] ?? 'Article',
                'open_access'    => (bool) ($entry['openaccess'] ?? false),
            ];
        }, $entries);
    }

    private function httpGet(string $url, array $headers = [], ?int &$code = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'Sangia-API-Engine/6.0',
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body     = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $code = (int) $httpCode;

        if ($httpCode !== 200 || !$body) return [];
        return json_decode($body, true) ?? [];
    }

    private function error(int $code, string $message): array
    {
        http_response_code($code);
        return ['status' => 'error', 'code' => $code, 'message' => $message];
    }
}
