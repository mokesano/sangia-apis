<?php
declare(strict_types=1);

namespace Sangia\Core\Shared\ApiClients;

/**
 * Menjalankan banyak permintaan GET sekaligus (curl_multi), dengan batas jumlah koneksi
 * bersamaan. Dipakai CitationModule dan CitationBatchModule: panggilan ke OpenAlex,
 * Crossref, OpenCitations, Semantic Scholar, dan PubMed tidak lagi berurutan, sehingga
 * lama satu putaran ≈ panggilan terlama, bukan jumlah semuanya.
 *
 * Tidak ada cache: hasil langsung dikembalikan ke pemanggil.
 *
 * OpenAlex (sejak 13 Feb 2026) mewajibkan API key: setiap URL OpenAlex memakai openAlexAuth()
 * (.env OPENALEX_API_KEY). Kode HTTP setiap permintaan terakhir tersimpan di $lastCodes dan
 * header Retry-After di $lastRetryAfter, supaya modul bisa meneruskan alasan kegagalan
 * (429 jatah habis, 401/403 kunci ditolak, 0 tidak terjangkau) alih-alih "502" umum.
 */
final class ParallelHttp
{
    public const USER_AGENT = 'Sangia-API-Engine/1.0 (mailto:api@sangia.org)';

    /** @var array<string,int> kode HTTP per kunci dari panggilan getRaw()/getJson() terakhir (0 = jaringan/waktu habis) */
    public static array $lastCodes = [];
    /** @var array<string,int> detik dari header Retry-After per kunci (bila dikirim sumber) */
    public static array $lastRetryAfter = [];

    /**
     * @param array<string, array{url:string, headers?:list<string>, timeout?:int}> $requests kunci bebas
     * @return array<string, array|null> JSON terurai per kunci; null bila gagal / bukan 2xx / bukan JSON
     */
    public static function getJson(array $requests, int $concurrency = 8, int $timeout = 20): array
    {
        $out = [];
        foreach (self::getRaw($requests, $concurrency, $timeout) as $key => $body) {
            if ($body === null) {
                $out[$key] = null;
                continue;
            }
            $data = json_decode($body, true);
            $out[$key] = is_array($data) ? $data : null;
        }
        return $out;
    }

    /**
     * @param array<string, array{url:string, headers?:list<string>, timeout?:int}> $requests
     * @return array<string, string|null>
     */
    public static function getRaw(array $requests, int $concurrency = 8, int $timeout = 20): array
    {
        $out = array_fill_keys(array_keys($requests), null);
        self::$lastCodes = array_fill_keys(array_keys($requests), 0);
        self::$lastRetryAfter = [];
        if ($requests === []) {
            return $out;
        }
        $ua = self::userAgent();

        $mh = curl_multi_init();
        $queue = $requests;
        $active = []; // (int) handle id => [key, handle]

        $add = static function () use (&$queue, &$active, $mh, $timeout, $ua): void {
            $key = array_key_first($queue);
            $req = $queue[$key];
            unset($queue[$key]);
            $ch = curl_init($req['url']);
            curl_setopt_array($ch, [
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use ($key): int {
                    if (stripos($line, 'retry-after:') === 0) {
                        $v = trim(substr($line, 12));
                        $s = ctype_digit($v) ? (int) $v : max(0, (int) strtotime($v) - time());
                        if ($s > 0) {
                            ParallelHttp::$lastRetryAfter[(string) $key] = $s;
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => (int) ($req['timeout'] ?? $timeout),
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_USERAGENT      => $ua,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $req['headers'] ?? []),
            ]);
            curl_multi_add_handle($mh, $ch);
            $active[(int) spl_object_id($ch)] = [$key, $ch];
        };

        while ($queue !== [] && count($active) < max(1, $concurrency)) {
            $add();
        }

        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
            while (($info = curl_multi_info_read($mh)) !== false) {
                $ch = $info['handle'];
                $id = (int) spl_object_id($ch);
                [$key] = $active[$id] ?? [null];
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $body = curl_multi_getcontent($ch);
                if ($key !== null) {
                    self::$lastCodes[$key] = $info['result'] === CURLE_OK ? $code : 0;
                    if ($info['result'] === CURLE_OK && $code >= 200 && $code < 300 && is_string($body) && $body !== '') {
                        $out[$key] = $body;
                    } else {
                        error_log(sprintf('[ParallelHttp] %s HTTP %d %s', self::redact((string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)), $code, curl_error($ch)));
                    }
                }
                unset($active[$id]);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if ($queue !== []) {
                    $add();
                    $running = true;
                }
            }
        } while (($running || $active !== []) && $status === CURLM_OK);

        foreach ($active as [, $ch]) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** User-Agent dengan mailto (jalur "polite" Crossref/OpenAlex). */
    public static function userAgent(): string
    {
        $mail = \Sangia\Api\Config\Config::get('OPENALEX_MAILTO', '') ?: \Sangia\Api\Config\Config::get('CROSSREF_MAILTO', '');
        return $mail ? 'Sangia-API-Engine/1.0 (mailto:' . $mail . ')' : self::USER_AGENT;
    }

    /**
     * Parameter autentikasi OpenAlex untuk query string: api_key=… (OPENALEX_API_KEY).
     * Tanpa kunci jatahnya sangat kecil (OpenAlex sejak 13 Feb 2026); mailto hanya cadangan
     * agar permintaan tetap sah — OpenAlex tidak lagi memakainya untuk "polite pool".
     */
    public static function openAlexAuth(): string
    {
        $key = trim((string) \Sangia\Api\Config\Config::get('OPENALEX_API_KEY', ''));
        if ($key !== '') {
            return 'api_key=' . rawurlencode($key);
        }
        return 'mailto=' . urlencode((string) \Sangia\Api\Config\Config::get('OPENALEX_MAILTO', 'api@sangia.org'));
    }

    /**
     * Crossref "polite pool": batas 10 permintaan/detik dengan 3 permintaan bersamaan (public pool
     * tanpa mailto: 5/detik, 1 bersamaan). Semua panggilan Crossref memakai CROSSREF_CONCURRENCY dan
     * crossrefMailto() di query string (selain mailto di User-Agent).
     */
    public const CROSSREF_CONCURRENCY = 3;

    public static function crossrefMailto(): string
    {
        $mail = (string) (\Sangia\Api\Config\Config::get('CROSSREF_MAILTO', '') ?: \Sangia\Api\Config\Config::get('OPENALEX_MAILTO', 'api@sangia.org'));
        return 'mailto=' . rawurlencode($mail);
    }

    /** Nama lama; sekarang sama dengan openAlexAuth(). */
    public static function openAlexMailto(): string
    {
        return self::openAlexAuth();
    }

    /**
     * Galat yang jelas untuk sumber hulu yang gagal (bukan selalu 502).
     *   429 → 429 (jatah harian/batas laju habis), 401/403 → 502 (kunci ditolak),
     *   0 → 504 (tidak terjangkau/waktu habis), lainnya → 502.
     */
    public static function upstreamError(string $source, string $key): array
    {
        $code = self::$lastCodes[$key] ?? 0;
        $retry = self::$lastRetryAfter[$key] ?? null;
        [$status, $msg] = match (true) {
            $code === 429 => [429, "$source rate limit or daily budget exceeded (HTTP 429)"],
            $code === 401 || $code === 403 => [502, "$source rejected the API key (HTTP $code) — check OPENALEX_API_KEY"],
            $code === 0 => [504, "$source could not be reached (timeout or network error)"],
            default => [502, "$source answered HTTP $code"],
        };
        return array_filter([
            'status' => 'error', 'code' => $status, 'message' => $msg,
            'upstream' => $source, 'upstream_status' => $code, 'retry_after' => $retry,
        ], static fn ($v) => $v !== null);
    }

    /** Sembunyikan api_key di URL sebelum ditulis ke log. */
    public static function redact(string $url): string
    {
        return (string) preg_replace('/([?&]api_key=)[^&]+/i', '$1***', $url);
    }

    /** DOI baku: huruf kecil, tanpa awalan https://doi.org/ atau doi:. '' bila bukan DOI. */
    public static function cleanDoi(?string $raw): string
    {
        $d = strtolower(trim((string) $raw));
        $d = (string) preg_replace('#^(https?://(dx\.)?doi\.org/|doi:\s*)#', '', $d);
        return str_starts_with($d, '10.') ? $d : '';
    }
}
