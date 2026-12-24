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
 */
final class ParallelHttp
{
    public const USER_AGENT = 'Sangia-API-Engine/1.0 (mailto:api@sangia.org)';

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
                    if ($info['result'] === CURLE_OK && $code >= 200 && $code < 300 && is_string($body) && $body !== '') {
                        $out[$key] = $body;
                    } else {
                        error_log(sprintf('[ParallelHttp] %s HTTP %d %s', (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), $code, curl_error($ch)));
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

    /** Parameter mailto untuk OpenAlex (polite pool). */
    public static function openAlexMailto(): string
    {
        return 'mailto=' . urlencode((string) \Sangia\Api\Config\Config::get('OPENALEX_MAILTO', 'api@sangia.org'));
    }

    /** DOI baku: huruf kecil, tanpa awalan https://doi.org/ atau doi:. '' bila bukan DOI. */
    public static function cleanDoi(?string $raw): string
    {
        $d = strtolower(trim((string) $raw));
        $d = (string) preg_replace('#^(https?://(dx\.)?doi\.org/|doi:\s*)#', '', $d);
        return str_starts_with($d, '10.') ? $d : '';
    }
}
