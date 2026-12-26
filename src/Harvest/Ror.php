<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use Sangia\Api\Config\Config;
use Sangia\Core\Shared\ApiClients\ParallelHttp;

/**
 * Klien ROR (Research Organization Registry) API v2 — https://api.ror.org/v2/organizations.
 *
 *  - fetch():  rekaman organisasi per ROR ID (nama kanonik, nama lain, negara, kota, situs).
 *  - match():  pencocokan teks afiliasi (?affiliation=…&single_search); hanya hasil yang ditandai
 *              ROR "chosen" yang dipakai, sehingga tidak menebak.
 *
 * Tanpa kunci; .env ROR_CLIENT_ID (opsional, gratis di https://ror.org/api-client-id) dikirim
 * sebagai header Client-Id. Tanpa Client-Id ROR membatasi 50 permintaan per 5 menit, dengan
 * Client-Id 2.000 — karena itu jumlah permintaan per putaran dibatasi HARVEST_ROR_PER_TICK.
 * Kode HTTP terakhir ada di $lastCodes (429 = jatah habis).
 */
final class Ror
{
    public const BASE = 'https://api.ror.org/v2/organizations';

    /** @var array<string,int> */
    public static array $lastCodes = [];

    /** "https://ror.org/00da1gf19", "ror.org/00da1gf19", "00da1gf19" → "https://ror.org/00da1gf19"; selain itu null. */
    public static function normalizeId(?string $raw): ?string
    {
        $raw = strtolower(trim((string) $raw));
        if (preg_match('~(?:^|ror\.org/)(0[a-z0-9]{6}\d{2})$~', $raw, $m)) {
            return 'https://ror.org/' . $m[1];
        }
        return null;
    }

    /**
     * @param list<string> $ids ROR ID (bentuk apa pun yang diterima normalizeId)
     * @return array<string, array|null> per ROR ID ternormalisasi: organisasi terurai (parse) | null
     */
    public static function fetch(array $ids): array
    {
        $req = [];
        foreach ($ids as $id) {
            $norm = self::normalizeId($id);
            if ($norm !== null) {
                $req[$norm] = ['url' => self::BASE . '/' . substr($norm, 16), 'headers' => self::headers()];
            }
        }
        $raw = ParallelHttp::getJson($req, 6, 15);
        self::$lastCodes = ParallelHttp::$lastCodes;
        $out = [];
        foreach ($raw as $key => $org) {
            $out[$key] = is_array($org) ? self::parse($org) : null;
        }
        return $out;
    }

    /**
     * @param array<string,string> $texts kunci bebas => teks afiliasi
     * @return array<string, array|false|null> organisasi terurai | false = tidak ada yang cocok | null = permintaan gagal
     */
    public static function match(array $texts): array
    {
        $req = [];
        foreach ($texts as $key => $text) {
            $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
            if ($text !== '') {
                $req[(string) $key] = [
                    'url'     => self::BASE . '?affiliation=' . rawurlencode(mb_substr($text, 0, 300)) . '&single_search',
                    'headers' => self::headers(),
                ];
            }
        }
        $raw = ParallelHttp::getJson($req, 6, 15);
        self::$lastCodes = ParallelHttp::$lastCodes;
        $out = [];
        foreach ($texts as $key => $_) {
            $key = (string) $key;
            if (!array_key_exists($key, $raw)) {
                $out[$key] = false;
                continue;
            }
            $res = $raw[$key];
            if (!is_array($res)) {
                $out[$key] = null;
                continue;
            }
            $out[$key] = false;
            foreach ((array) ($res['items'] ?? []) as $item) {
                if (!empty($item['chosen']) && is_array($item['organization'] ?? null)) {
                    $out[$key] = self::parse($item['organization']) ?? false;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * @return array{ror_id:string,name:string,acronym:?string,country:?string,city:?string,website:?string,status:string,successor:?string,aliases:list<array{alias:string,kind:string,lang:?string}>}|null
     */
    public static function parse(array $org): ?array
    {
        $id = self::normalizeId((string) ($org['id'] ?? ''));
        if ($id === null) {
            return null;
        }
        $display = '';
        $acronym = null;
        $aliases = [];
        foreach ((array) ($org['names'] ?? []) as $n) {
            $value = trim((string) ($n['value'] ?? ''));
            $types = (array) ($n['types'] ?? []);
            if ($value === '') {
                continue;
            }
            if (in_array('ror_display', $types, true)) {
                $display = $value;
            }
            $kind = in_array('acronym', $types, true) ? 'acronym' : (in_array('alias', $types, true) ? 'alias' : 'label');
            if ($kind === 'acronym' && $acronym === null) {
                $acronym = $value;
            }
            $aliases[] = ['alias' => mb_substr($value, 0, 255), 'kind' => $kind, 'lang' => isset($n['lang']) ? mb_substr((string) $n['lang'], 0, 10) : null];
        }
        if ($display === '') {
            $display = (string) ($aliases[0]['alias'] ?? '');
        }
        if ($display === '') {
            return null;
        }
        $geo = $org['locations'][0]['geonames_details'] ?? [];
        $country = strtoupper(trim((string) ($geo['country_code'] ?? '')));
        $website = null;
        foreach ((array) ($org['links'] ?? []) as $l) {
            if (($l['type'] ?? '') === 'website' && !empty($l['value'])) {
                $website = mb_substr((string) $l['value'], 0, 512);
                break;
            }
        }
        $successor = null;
        foreach ((array) ($org['relationships'] ?? []) as $r) {
            if (($r['type'] ?? '') === 'successor') {
                $successor = self::normalizeId((string) ($r['id'] ?? ''));
                break;
            }
        }
        return [
            'ror_id'    => $id,
            'name'      => mb_substr($display, 0, 255),
            'acronym'   => $acronym !== null ? mb_substr($acronym, 0, 50) : null,
            'country'   => preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            'city'      => isset($geo['name']) ? mb_substr((string) $geo['name'], 0, 100) : null,
            'website'   => $website,
            'status'    => (string) ($org['status'] ?? 'active'),
            'successor' => $successor,
            'aliases'   => $aliases,
        ];
    }

    /** @return list<string> */
    private static function headers(): array
    {
        $h = ['Accept: application/json'];
        $client = trim((string) Config::get('ROR_CLIENT_ID', ''));
        if ($client !== '') {
            $h[] = 'Client-Id: ' . $client;
        }
        return $h;
    }
}
