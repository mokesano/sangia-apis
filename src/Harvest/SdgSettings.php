<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Sangia\Core\Modules\SDG\Config\SdgDictionary;
use Sangia\Core\Modules\SDG\Config\VersionConfig;
use Sangia\Core\Modules\SDG\Services\Evaluator\LevelV4Evaluator;
use Sangia\Core\Modules\SDG\Services\SdgAnalyzer;
use Sangia\Core\Modules\SDG\Services\SdgClassifier;
use Throwable;

/**
 * Pengaturan klasifikasi SDG untuk harvester.
 *
 *   - Pekerjaan pengguna API eksternal (source "api"): versi yang dipilih pemohon (v1–v5, bawaan v5)
 *     dengan bobot bawaan versi itu (VersionConfig).
 *   - Semua pekerjaan lain (Sciecola, penyegaran, penemuan, tugas pengayaan): pengaturan admin
 *     Sciecola — tabel app_settings, grup "sdg" (Sciecola\Support\AppSettings, Admin → Konfigurasi
 *     Analisis): versi dasar + bobot keyword/similarity/substantive/causal, max SDG, ambang.
 *     Digabung ke VersionConfig dengan aturan yang sama seperti POST /api/v1/sdg/{v}/classify
 *     (SdgController::classify, bobot "dari Sangia Sciecola admin").
 *
 * Pengaturan admin dibaca sekali per putaran harvester, jadi perubahan di admin berlaku pada
 * putaran berikutnya.
 */
final class SdgSettings
{
    public const API_VERSIONS = ['v1', 'v2', 'v3', 'v4', 'v5'];

    /** @var array<string,array{version:string,config:array,analyzer:?SdgAnalyzer}> */
    private array $cache = [];

    public function __construct(private PDO $pdo)
    {
    }

    /** Kunci pengaturan untuk satu pekerjaan: "api:v3" atau "sciecola". */
    public static function keyFor(array $job): string
    {
        if (($job['source'] ?? '') === 'api') {
            $v = strtolower((string) ($job['progress']['sdg_version'] ?? 'v5'));
            return 'api:' . (in_array($v, self::API_VERSIONS, true) ? $v : 'v5');
        }
        return 'sciecola';
    }

    /** Label versi yang disimpan di work_sdgs.sdg_version. */
    public function version(string $key): string
    {
        return $this->resolve($key)['version'];
    }

    /** Konfigurasi akhir (untuk dicatat di hasil pekerjaan). */
    public function config(string $key): array
    {
        return $this->resolve($key)['config'];
    }

    public function analyzer(string $key): SdgAnalyzer
    {
        $r = &$this->cache[$key];
        if ($r === null) {
            $this->resolve($key);
            $r = &$this->cache[$key];
        }
        if ($r['analyzer'] === null) {
            $dict = new SdgDictionary();
            $r['analyzer'] = new SdgAnalyzer(new SdgClassifier($dict), new LevelV4Evaluator(), $dict, $r['config']);
        }
        return $r['analyzer'];
    }

    /** @return array{version:string,config:array,analyzer:?SdgAnalyzer} */
    private function resolve(string $key): array
    {
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        if (str_starts_with($key, 'api:')) {
            $v = substr($key, 4);
            return $this->cache[$key] = ['version' => $v, 'config' => VersionConfig::get($v), 'analyzer' => null];
        }
        $admin = $this->adminSettings();
        $v = in_array($admin['version'] ?? '', self::API_VERSIONS, true) ? (string) $admin['version'] : 'v5';
        $cfg = VersionConfig::get($v);
        $w = array_intersect_key($admin, ['keyword' => 1, 'similarity' => 1, 'substantive' => 1, 'causal' => 1]);
        $w = array_map('floatval', array_filter($w, 'is_numeric'));
        if (count($w) === 4 && abs(array_sum($w) - 1.0) <= 0.011) {
            $cfg = array_merge($cfg, $w);
        }
        if (isset($admin['maxSdgs']) && is_numeric($admin['maxSdgs'])) {
            $cfg['max_sdgs'] = max(1, min(17, (int) $admin['maxSdgs']));
        }
        foreach (['min' => 'thresholdMin', 'confidence' => 'thresholdConfidence', 'high' => 'thresholdHigh'] as $t => $k) {
            if (isset($admin[$k]) && is_numeric($admin[$k])) {
                $cfg['thresholds'][$t] = max(0.0, min(1.0, (float) $admin[$k]));
            }
        }
        return $this->cache[$key] = ['version' => $v, 'config' => $cfg, 'analyzer' => null];
    }

    /** app_settings.setting_group = 'sdg' (kosong bila belum pernah disimpan admin). */
    private function adminSettings(): array
    {
        try {
            $st = $this->pdo->prepare('SELECT value_json FROM app_settings WHERE setting_group = ?');
            $st->execute(['sdg']);
            $v = json_decode((string) $st->fetchColumn(), true);
            return is_array($v) ? $v : [];
        } catch (Throwable $e) {
            error_log('[SdgSettings] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Klasifikasi satu karya dengan kunci baku "SDG<n>" seperti yang dibaca ResearchStore::syncSdgs.
     * @return array{sdgs:list<string>,sdg_confidence:array,contributor_types:array,contribution_pathways:array,detailed_analysis:array}
     */
    public function classify(string $key, string $title, string $abstract): array
    {
        $a = $this->analyzer($key)->analyzeWork($title, $abstract);
        $norm = static fn ($k): ?string => ($n = (int) preg_replace('/\D/', '', (string) $k)) >= 1 && $n <= 17 ? 'SDG' . $n : null;
        $map = static function (mixed $list) use ($norm): array {
            $out = [];
            foreach ((array) $list as $k => $v) {
                if (($kk = $norm($k)) !== null) $out[$kk] = $v;
            }
            return $out;
        };
        return [
            'sdgs'                  => array_values(array_filter(array_map($norm, (array) ($a['sdgs'] ?? [])))),
            'sdg_confidence'        => $map($a['sdg_confidence'] ?? []),
            'contributor_types'     => $map($a['contributor_types'] ?? []),
            'contribution_pathways' => $map($a['contribution_pathways'] ?? []),
            'detailed_analysis'     => $map($a['detailed_analysis'] ?? []),
        ];
    }
}
