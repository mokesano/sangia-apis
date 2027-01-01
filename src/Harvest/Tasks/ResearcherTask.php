<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest\Tasks;

use PDO;
use Sangia\Api\Controllers\ResearcherController;
use Throwable;

/**
 * Tugas harvester "researchers": profil Scopus/SINTA peneliti yang ID-nya diketahui (ID dari
 * pemilik di user_external_ids, atau Scopus Author ID dari profil ORCID) diperbarui dan disimpan
 * ke researcher_external_profiles, sekaligus mengisi researchers.scopus_id / sinta_id.
 * Salinan setia Sciecola\Researcher\ResearcherSources::step/lookup/store/normalize (dahulu cron
 * aplikasi Sciecola lewat HTTP); kini lookup dipanggil langsung (ResearcherController::lookupData).
 * Halaman profil Sciecola tetap membaca baris yang sama. Bila logika di Sciecola berubah, ubah juga di sini.
 */
final class ResearcherTask
{
    private const FRESH     = 604800;  // 7 hari: dipakai halaman tanpa mengambil ulang
    private const REFRESH   = 2592000; // 30 hari: diperbarui cron
    private const RETRY     = 3600;    // 1 jam: lookup gagal dicoba lagi
    private const PER_STEP  = 10;

    /** @return array<string,mixed>|null */
    public static function lookup(string $type, string $id, ?PDO $pdo = null, ?string $orcid = null, int $maxAge = self::FRESH): ?array
    {
        $row = $pdo !== null ? self::stored($pdo, $type, $id) : null;
        if ($row !== null) {
            $age = time() - (int) strtotime((string) $row['fetched_at']);
            if ($age < ((int) $row['ok'] ? $maxAge : self::RETRY)) {
                return (int) $row['ok'] ? (json_decode((string) $row['data_json'], true) ?: null) : null;
            }
        }
        // modul sangia-apis dipanggil langsung (tanpa HTTP)
        $res  = (new ResearcherController())->lookupData($type, $id);
        $r    = ['code' => ($res['status'] ?? '') === 'success' ? 200 : (int) ($res['code'] ?? 502)];
        $data = $r['code'] === 200 && ($res['status'] ?? '') === 'success' && is_array($res['profile'] ?? null) ? self::normalize($type, $id, $res['profile']) : null;
        $gone = in_array($r['code'], [400, 404, 501], true); // tidak ada / tidak didukung: tandai

        if ($pdo !== null && ($data !== null || $gone || $row === null)) {
            self::store($pdo, $type, $id, $orcid, $data, $data === null ? ('HTTP ' . $r['code'] . ' ' . mb_substr((string) ($res['message'] ?? ''), 0, 200)) : null);
        }
        if ($data === null && $row !== null && (int) $row['ok'] && !$gone) {
            return json_decode((string) $row['data_json'], true) ?: null; // layanan sedang gagal: pakai data terakhir
        }
        return $data;
    }

    /** @return array{ok:int|string,data_json:?string,fetched_at:string}|null */
    private static function stored(PDO $pdo, string $type, string $id): ?array
    {
        try {
            $st = $pdo->prepare('SELECT ok, data_json, fetched_at FROM researcher_external_profiles WHERE source = ? AND external_id = ?');
            $st->execute([$type, $id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            error_log('[ResearcherSources] read: ' . $e->getMessage());
            return null;
        }
    }

    private static function store(PDO $pdo, string $type, string $id, ?string $orcid, ?array $data, ?string $error): void
    {
        try {
            $t = 'researcher_external_profiles';
            $now = date('Y-m-d H:i:s');
            $json = $data !== null ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null;
            $up = $pdo->prepare("UPDATE {$t} SET orcid = COALESCE(?, orcid), ok = ?, data_json = COALESCE(?, data_json), error = ?, fetched_at = ? WHERE source = ? AND external_id = ?");
            $up->execute([$orcid ? strtoupper($orcid) : null, $data !== null ? 1 : 0, $json, $error, $now, $type, $id]);
            if ($up->rowCount() === 0) {
                $pdo->prepare("INSERT INTO {$t} (source, external_id, orcid, ok, data_json, error, fetched_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$type, $id, $orcid ? strtoupper($orcid) : null, $data !== null ? 1 : 0, $json, $error, $now]);
            }
            if ($orcid && $data !== null) {
                $col = $type === 'sinta' ? 'sinta_id' : 'scopus_id';
                $pdo->prepare("UPDATE researchers SET {$col} = ? WHERE orcid = ? AND ({$col} IS NULL OR {$col} = '')")
                    ->execute([$id, strtoupper($orcid)]);
            }
        } catch (Throwable $e) {
            error_log('[ResearcherSources] store: ' . $e->getMessage());
        }
    }

    /**
     * Cron aplikasi: perbarui profil Scopus/SINTA peneliti yang ID-nya diketahui.
     * @return array{ran:bool, checked:int, ok:int, failed:int}
     */
    public static function step(PDO $pdo, float $budget = 25.0): array
    {
        $out = ['ran' => false, 'checked' => 0, 'ok' => 0, 'failed' => 0];
        $deadline = microtime(true) + $budget;

        // Scopus Author ID dari profil ORCID tersimpan → researchers.scopus_id (sekali per peneliti)
        try {
            $st = $pdo->query("SELECT orcid, profile_cache_json FROM researchers
                WHERE (scopus_id IS NULL OR scopus_id = '') AND profile_cache_json LIKE '%Scopus Author ID%' LIMIT 300");
            $set = $pdo->prepare('UPDATE researchers SET scopus_id = ? WHERE orcid = ?');
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $p = json_decode((string) $r['profile_cache_json'], true);
                foreach ((array) ($p['external_ids'] ?? []) as $ext) {
                    if (strcasecmp(trim((string) ($ext['type'] ?? '')), 'Scopus Author ID') === 0 && preg_match('/^\d{6,12}$/', (string) ($ext['value'] ?? ''))) {
                        $set->execute([(string) $ext['value'], $r['orcid']]);
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[ResearcherSources] scopus_id: ' . $e->getMessage());
        }

        // Kandidat: ID yang diisi pemilik + researchers.scopus_id
        $cand = [];
        try {
            foreach ($pdo->query("SELECT orcid, id_type, external_id FROM user_external_ids WHERE id_type IN ('scopus','sinta')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cand[$r['id_type'] . ':' . $r['external_id']] = [$r['id_type'], (string) $r['external_id'], (string) $r['orcid']];
            }
        } catch (Throwable) {
        }
        foreach ($pdo->query("SELECT orcid, scopus_id FROM researchers WHERE scopus_id IS NOT NULL AND scopus_id <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cand['scopus:' . $r['scopus_id']] ??= ['scopus', (string) $r['scopus_id'], (string) $r['orcid']];
        }
        if ($cand === []) {
            return $out;
        }

        // Yang belum pernah diambil dulu, lalu yang paling lama
        $fetched = [];
        foreach ($pdo->query('SELECT source, external_id, ok, fetched_at FROM ' . 'researcher_external_profiles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fetched[$r['source'] . ':' . $r['external_id']] = [(int) $r['ok'], (int) strtotime((string) $r['fetched_at'])];
        }
        $due = [];
        foreach ($cand as $k => $c) {
            $f = $fetched[$k] ?? null;
            $age = $f ? time() - $f[1] : PHP_INT_MAX;
            if ($f === null || $age >= ($f[0] ? self::REFRESH : 86400)) {
                $due[$k] = $f ? $f[1] : 0;
            }
        }
        asort($due);
        foreach (array_slice(array_keys($due), 0, self::PER_STEP) as $k) {
            if (microtime(true) > $deadline) {
                break;
            }
            [$type, $id, $orcid] = $cand[$k];
            $out['ran'] = true;
            $out['checked']++;
            $data = self::lookup($type, $id, $pdo, $orcid, 0);
            $out[$data !== null ? 'ok' : 'failed']++;
        }
        return $out;
    }

    private static function score(mixed $s): ?float
    {
        if (is_array($s)) $s = $s['overall'] ?? null;
        return is_numeric($s) ? (float) $s : null;
    }

    /** Bentuk ringkas dan seragam; kolom kosong dibuang. */
    private static function normalize(string $type, string $id, array $p): ?array
    {
        $affiliation = trim((string) ($p['univ'] ?? ''));
        $subjects = array_values(array_unique(array_filter(array_map(
            static fn ($s) => trim(is_array($s) ? (string) ($s['name'] ?? $s['text'] ?? '') : (string) $s),
            (array) ($p['researchAreas'] ?? [])
        ))));
        $metrics = array_filter([
            'documents' => (int) ($p['publications'] ?? 0) ?: null,
            'citations' => (int) ($p['citations'] ?? 0) ?: null,
            'h_index'   => (int) ($p['hIndex'] ?? 0) ?: null,
        ], static fn ($v) => $v !== null);
        $url = $type === 'sinta'
            ? ($p['socialLinks']['sinta'] ?? 'https://sinta.kemdiktisaintek.go.id/authors/profile/' . rawurlencode($id))
            : ($p['socialLinks']['scopus'] ?? 'https://www.scopus.com/authid/detail.uri?authorId=' . rawurlencode($id));

        if ($affiliation === '' && $subjects === [] && $metrics === []) {
            return null;
        }
        return [
            'source'      => $type,
            'id'          => $id,
            'url'         => $url,
            'name'        => trim((string) ($p['name'] ?? '')) ?: null,
            'affiliation' => $affiliation !== '' ? $affiliation : null,
            'subjects'    => $subjects,
            'metrics'     => $metrics,
            'sinta_score' => $type === 'sinta' ? self::score($p['sinta']['score'] ?? null) : null,
        ];
    }
}
