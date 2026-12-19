<?php
declare(strict_types=1);

namespace Sangia\Core\Modules\Sinta;

/**
 * SINTA Module — scrapes SINTA journal metrics and author (researcher) profiles.
 *
 * SINTA tidak menyediakan API JSON publik, jadi data diambil dari halaman HTML
 * publik (https://sinta.kemdiktisaintek.go.id/journals, /authors/profile/{id}).
 * Parser dibuat toleran: DOM (kelas CSS SINTA 3) lebih dulu, lalu fallback regex
 * pada teks polos bila tata letak berubah.
 *
 * No result caching here. Sangia Sciecola owns all persistence:
 *   response includes 'raw_data' so Sangia Sciecola can save results to its DB.
 */
class SintaModule
{
    private const BASE_URL = 'https://sinta.kemdiktisaintek.go.id';
    private const TIMEOUT  = 20;

    public function getScore(string $issn, bool $refresh = false): array
    {
        $issn = $this->normalizeIssn($issn);
        if (!$issn) {
            return $this->error(400, 'Invalid ISSN format. Expected XXXX-XXXX.');
        }

        $data = $this->scrape($issn);
        if (empty($data)) {
            return $this->error(404, "Journal with ISSN $issn not found in SINTA");
        }

        return array_merge(
            ['status' => 'success', 'api_version' => 'v2.1-modular'],
            $data,
            [
                'meta'       => ['last_update' => date('Y-m-d H:i:s')],
                'cache_info' => ['from_cache' => false],
                // Sangia Sciecola should save this to its journal_profiles_cache table
                'raw_data'   => [
                    'issn'       => $issn,
                    'sinta'      => $data,
                    'fetched_at' => date('c'),
                ],
            ]
        );
    }

    /**
     * Profil peneliti SINTA berdasarkan SINTA ID (angka).
     *
     * @return array{status:string, author?:array, publications?:array, raw_data?:array, code?:int, message?:string}
     */
    public function getAuthor(string $sintaId): array
    {
        $sintaId = trim($sintaId);
        if (!preg_match('/^\d{1,10}$/', $sintaId)) {
            return $this->error(400, 'Invalid SINTA ID. Expected digits only (e.g. 6082456).');
        }

        $url  = self::BASE_URL . '/authors/profile/' . $sintaId;
        $html = $this->fetchHtml($url, $httpCode, $curlError);
        if ($html === null) {
            if ($httpCode === 404) {
                return $this->error(404, "SINTA author $sintaId not found");
            }
            // Sertakan penyebab (kode HTTP dari SINTA atau pesan cURL) agar mudah didiagnosis.
            $why = $httpCode > 0 ? "HTTP $httpCode" : ($curlError !== '' ? $curlError : 'no response');
            return $this->error(502, "SINTA could not be reached ($why).");
        }

        $author = $this->parseAuthorProfile($html, $sintaId);
        if ($author === null) {
            return $this->error(404, "SINTA author $sintaId not found");
        }
        $publications = $this->parseAuthorPublications($html);

        return [
            'status'       => 'success',
            'data_source'  => 'sinta',
            'author'       => $author,
            'publications' => $publications,
            'raw_data'     => [
                'sinta_id'     => $sintaId,
                'author'       => $author,
                'publications' => $publications,
                'source_url'   => $url,
                'fetched_at'   => date('c'),
            ],
        ];
    }

    /**
     * Mengurai kepala profil, skor SINTA, dan tabel statistik Scopus/GScholar/WOS.
     * Publik agar bisa diuji dengan HTML contoh.
     */
    public function parseAuthorProfile(string $html, string $sintaId): ?array
    {
        $xp   = $this->xpath($html);
        $text = $this->plainText($html);

        // Nama: <h3><a href=".../authors/profile/{id}">NAMA</a></h3>, fallback <title>.
        $name = '';
        if ($xp) {
            $name = $this->firstText($xp, "//h3/a[contains(@href,'/authors/profile/')]")
                 ?: $this->firstText($xp, "//*[contains(@class,'profile-name')]");
        }
        if ($name === '' && preg_match('/<title>\s*(.*?)\s*<\/title>/si', $html, $m)) {
            $t = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $t = trim((string) preg_replace('/\s*[-|]\s*SINTA.*$/i', '', $t));
            if ($t !== '' && stripos($t, 'sinta') === false) $name = $t;
        }

        $affiliation = $affiliationId = $department = '';
        if ($xp) {
            foreach ($this->nodes($xp, "//a[contains(@href,'/affiliations/profile/')]") as $a) {
                // DOMNodeList berisi DOMNode; getAttribute() hanya ada di DOMElement.
                if (!$a instanceof \DOMElement) continue;
                $affiliation = $this->clean($a->textContent);
                if (preg_match('~/affiliations/profile/(\d+)~', $a->getAttribute('href'), $m)) {
                    $affiliationId = $m[1];
                }
                if ($affiliation !== '') break;
            }
            $department = $this->firstText($xp, "//a[contains(@href,'/departments/profile/')]");
        }

        $subjects = [];
        if ($xp) {
            foreach ($this->nodes($xp, "//*[contains(@class,'subject-list')]//a | //*[contains(@class,'subject-list')]//li[not(a)]") as $n) {
                $s = $this->clean($n->textContent);
                if ($s !== '' && !in_array($s, $subjects, true)) $subjects[] = $s;
            }
        }

        // Skor: <div class="pr-num">449</div><div class="pr-txt">SINTA Score Overall</div>
        $scores = ['overall' => null, '3_years' => null, 'affiliation' => null, 'affiliation_3_years' => null];
        if (preg_match_all('~class="[^"]*pr-num[^"]*"[^>]*>\s*([\d.,]+)\s*<.*?class="[^"]*pr-txt[^"]*"[^>]*>\s*([^<]+)<~si', $html, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $this->assignScore($scores, $this->clean($m[2]), $this->num($m[1]));
            }
        }
        // Fallback teks: "122 SINTA Score 3Yr" / "SINTA Score 3Yr : 122" (angka sebelum label dicoba dulu,
        // sesuai urutan kartu SINTA: nilai di atas, label di bawah).
        foreach ([
            '3_years'             => 'SINTA Score 3\s*Yr',
            'affiliation_3_years' => 'Affil(?:iation)? Score 3\s*Yr',
            'overall'             => 'SINTA Score(?: Overall)?(?!\s*3)',
            'affiliation'         => 'Affil(?:iation)? Score(?! 3)',
        ] as $key => $label) {
            if ($scores[$key] !== null) continue;
            if (preg_match('/([\d.,]+)\s+' . $label . '/i', $text, $m)
                || preg_match('/' . $label . '\s*:\s*([\d.,]+)/i', $text, $m)) {
                $scores[$key] = $this->num($m[1]);
            }
        }

        $stats = $this->parseStatTable($xp);
        // Fallback teks untuk kartu daftar penulis: "Scopus H-Index : 18 GS H-Index : 28"
        if (($stats['h_index']['scopus'] ?? null) === null && preg_match('/Scopus H-Index\s*:?\s*(\d+)/i', $text, $m)) {
            $stats['h_index']['scopus'] = (int) $m[1];
        }
        if (($stats['h_index']['scholar'] ?? null) === null && preg_match('/(?:GS|Google Scholar|GScholar) H-Index\s*:?\s*(\d+)/i', $text, $m)) {
            $stats['h_index']['scholar'] = (int) $m[1];
        }

        $hasStats = false;
        array_walk_recursive($stats, function ($v) use (&$hasStats) { if ($v !== null) $hasStats = true; });
        if ($name === '' && !$hasStats && $scores['overall'] === null) {
            return null; // bukan halaman profil (mis. halaman pencarian kosong / error)
        }

        return [
            'sinta_id'       => $sintaId,
            'name'           => $name,
            'affiliation'    => $affiliation,
            'affiliation_id' => $affiliationId ?: null,
            'department'     => $department,
            'subjects'       => $subjects,
            'sinta_score'    => $scores,
            'articles'       => $stats['articles'],
            'citations'      => $stats['citations'],
            'cited_docs'     => $stats['cited_docs'],
            'h_index'        => $stats['h_index'],
            'i10_index'      => $stats['i10_index'],
            'g_index'        => $stats['g_index'],
            'profile_url'    => self::BASE_URL . '/authors/profile/' . $sintaId,
        ];
    }

    /**
     * Daftar publikasi yang tampil di halaman profil (tab default SINTA: Scopus).
     * Item: .ar-list-item → .ar-title a, .ar-pub, .ar-year, .ar-cited, .ar-quartile.
     *
     * @return list<array{title:string, journal:string, year:int, citations:int, url:?string, quartile:?string, doi:?string}>
     */
    public function parseAuthorPublications(string $html): array
    {
        $xp = $this->xpath($html);
        if (!$xp) return [];

        $out = [];
        foreach ($this->nodes($xp, "//*[contains(concat(' ',normalize-space(@class),' '),' ar-list-item ')]") as $item) {
            $titleNode = $this->firstNode($xp, ".//*[contains(@class,'ar-title')]//a", $item)
                      ?? $this->firstNode($xp, ".//*[contains(@class,'ar-title')]", $item);
            $title = $titleNode ? $this->clean($titleNode->textContent) : '';
            if ($title === '') continue;

            $url = null;
            if ($titleNode instanceof \DOMElement && $titleNode->hasAttribute('href')) {
                $url = trim($titleNode->getAttribute('href')) ?: null;
            }
            $journal = $this->firstText($xp, ".//*[contains(@class,'ar-pub')]", $item);
            $yearTxt = $this->firstText($xp, ".//*[contains(@class,'ar-year')]", $item);
            $citeTxt = $this->firstText($xp, ".//*[contains(@class,'ar-cited')]", $item);
            $quart   = $this->firstText($xp, ".//*[contains(@class,'ar-quartile')]", $item);

            $doi = null;
            if ($url && preg_match('~(10\.\d{4,9}/[^\s"<>]+)~', urldecode($url), $m)) {
                $doi = rtrim($m[1], '.');
            }

            $out[] = [
                'title'     => $title,
                'journal'   => $journal,
                'year'      => preg_match('/(19|20)\d{2}/', $yearTxt, $m) ? (int) $m[0] : 0,
                'citations' => preg_match('/\d+/', str_replace(',', '', $citeTxt), $m) ? (int) $m[0] : 0,
                'url'       => $url,
                'quartile'  => $quart !== '' ? $quart : null,
                'doi'       => $doi,
            ];
        }
        return $out;
    }

    /** Tabel statistik: header Scopus | GScholar | WOS; baris Article, Citation, Cited Document, H-Index, i10-Index, G-Index. */
    private function parseStatTable(?\DOMXPath $xp): array
    {
        $empty = ['scopus' => null, 'scholar' => null, 'wos' => null];
        $stats = [
            'articles' => $empty, 'citations' => $empty, 'cited_docs' => $empty,
            'h_index' => $empty, 'i10_index' => $empty, 'g_index' => $empty,
        ];
        if (!$xp) return $stats;

        $rowMap = [
            'article'        => 'articles',
            'document'       => 'articles',
            'citation'       => 'citations',
            'cited document' => 'cited_docs',
            'cited doc'      => 'cited_docs',
            'h-index'        => 'h_index',
            'i10-index'      => 'i10_index',
            'g-index'        => 'g_index',
        ];

        foreach ($this->nodes($xp, '//table') as $table) {
            // Kolom dari header
            $cols = [];
            foreach ($this->nodes($xp, './/thead//th | .//tr[1]/th', $table) as $i => $th) {
                $h = strtolower($this->clean($th->textContent));
                $cols[$i] = str_contains($h, 'scopus') ? 'scopus'
                    : (str_contains($h, 'scholar') ? 'scholar'
                    : (str_contains($h, 'wos') || str_contains($h, 'web of science') ? 'wos' : null));
            }
            if (!array_filter($cols)) continue;

            foreach ($this->nodes($xp, './/tbody/tr | .//tr[td]', $table) as $tr) {
                $cells = [];
                foreach ($this->nodes($xp, './td|./th', $tr) as $c) $cells[] = $this->clean($c->textContent);
                if (count($cells) < 2) continue;
                $label = strtolower($cells[0]);
                $key = null;
                // urutan penting: "cited document" sebelum "citation"/"document"
                foreach (['cited document', 'cited doc', 'citation', 'article', 'document', 'h-index', 'i10-index', 'g-index'] as $needle) {
                    if (str_contains($label, $needle)) { $key = $rowMap[$needle]; break; }
                }
                if ($key === null) continue;
                foreach ($cells as $i => $v) {
                    if ($i === 0 || empty($cols[$i])) continue;
                    $stats[$key][$cols[$i]] = $v === '' ? null : $this->num($v, true);
                }
            }
            break; // tabel statistik pertama yang cocok
        }
        return $stats;
    }

    private function assignScore(array &$scores, string $label, float|int|null $value): void
    {
        $l = strtolower($label);
        $three = (bool) preg_match('/3\s*y/', $l);
        $affil = str_contains($l, 'affil');
        $key = $affil ? ($three ? 'affiliation_3_years' : 'affiliation') : ($three ? '3_years' : 'overall');
        if ($scores[$key] === null) $scores[$key] = $value;
    }

    private function xpath(string $html): ?\DOMXPath
    {
        if (!class_exists(\DOMDocument::class)) return null;
        $doc  = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok   = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $ok ? new \DOMXPath($doc) : null;
    }

    /**
     * DOMXPath::query() bisa mengembalikan false (ekspresi tidak valid); selalu kembalikan iterable.
     *
     * @return \DOMNodeList<\DOMNode>|array<never>
     */
    private function nodes(\DOMXPath $xp, string $query, ?\DOMNode $ctx = null): \DOMNodeList|array
    {
        $list = $ctx ? $xp->query($query, $ctx) : $xp->query($query);
        return $list instanceof \DOMNodeList ? $list : [];
    }

    private function firstNode(\DOMXPath $xp, string $query, ?\DOMNode $ctx = null): ?\DOMNode
    {
        foreach ($this->nodes($xp, $query, $ctx) as $n) {
            return $n;
        }
        return null;
    }

    private function firstText(\DOMXPath $xp, string $query, ?\DOMNode $ctx = null): string
    {
        foreach ($this->nodes($xp, $query, $ctx) as $n) {
            $t = $this->clean($n->textContent);
            if ($t !== '') return $t;
        }
        return '';
    }

    private function plainText(string $html): string
    {
        $html = (string) preg_replace('~<(script|style)\b.*?</\1>~si', ' ', $html);
        return $this->clean(html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function clean(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $s)));
    }

    private function num(string $s, bool $intOnly = false): int|float|null
    {
        $s = str_replace([',', ' '], '', trim($s));
        if ($s === '' || !is_numeric($s)) return null;
        return ($intOnly || !str_contains($s, '.')) ? (int) $s : (float) $s;
    }

    private function scrape(string $issn): array
    {
        $url  = self::BASE_URL . '/journals?q=' . urlencode($issn) . '&search=1&sinta=1';
        $html = $this->fetchHtml($url);
        if (!$html) return [];

        $data = $this->parseJournalCard($html, $issn);
        if (!empty($data)) return $data;

        $url2  = self::BASE_URL . '/journals/profile?issn=' . urlencode(str_replace('-', '', $issn));
        $html2 = $this->fetchHtml($url2);
        return $html2 ? $this->parseJournalCard($html2, $issn) : [];
    }

    private function parseJournalCard(string $html, string $issn): array
    {
        preg_match('/<h3[^>]*class="[^"]*journal-title[^"]*"[^>]*>(.*?)<\/h3>/si', $html, $titleMatch);
        $title = trim(strip_tags($titleMatch[1] ?? ''));

        preg_match('/sinta[-\s]?(?:grade|score|rank)?[:\s]*([SQ][1-6]|\d+\.?\d*)/i', $html, $gradeMatch);
        $grade = $gradeMatch[1] ?? null;

        preg_match('/impact[:\s]*([0-9]+\.?[0-9]*)/i', $html, $impactMatch);
        $impact = $impactMatch[1] ?? null;

        preg_match('/\/journals\/profile\/(\d+)/', $html, $idMatch);
        $sintaId = $idMatch[1] ?? null;

        if (empty($title) && empty($grade) && empty($sintaId)) return [];

        return [
            'issn'      => $issn,
            'title'     => $title ?: null,
            'impact'    => $impact,
            'grade'     => $grade,
            'sinta_id'  => $sintaId,
            'sinta_url' => $sintaId ? self::BASE_URL . '/journals/profile/' . $sintaId : null,
        ];
    }

    private function fetchHtml(string $url, ?int &$httpCode = null, ?string &$curlError = null): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; SangiaBot/1.0; +https://sangia.org)',
            CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml'],
        ]);
        $body     = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        return ($httpCode === 200 && $body) ? $body : null;
    }

    private function normalizeIssn(string $issn): ?string
    {
        $clean = preg_replace('/[^0-9Xx]/', '', $issn);
        if (strlen($clean) !== 8) return null;
        return substr($clean, 0, 4) . '-' . strtoupper(substr($clean, 4));
    }

    private function error(int $code, string $message): array
    {
        http_response_code($code);
        return ['status' => 'error', 'code' => $code, 'message' => $message];
    }
}
