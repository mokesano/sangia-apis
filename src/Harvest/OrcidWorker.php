<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;

/**
 * Pekerjaan "orcid": merayapi satu peneliti sampai semua karyanya tersimpan.
 *
 *   1. init   person, employments, educations, works (ORCID) → researchers.profile_cache_json +
 *             semua karya ber-DOI sebagai stub di publications (artikel langsung bertambah)
 *   2. batch  per BATCH karya: detail ORCID + Crossref + abstrak → klasifikasi SDG mesin
 *             sangia-apis (SdgSettings: pengaturan admin Sciecola, atau versi v1–v5 pilihan
 *             pengguna API eksternal) → publications, publication_authors, work_sdgs
 *
 * progress_json menyimpan titik lanjut {stage, offset, total, stubs, mode}, sehingga pekerjaan
 * yang terhenti karena batas waktu dilanjutkan dari batch berikutnya pada putaran lain.
 * mode "new" (bawaan, juga untuk penyegaran) hanya mengklasifikasi DOI yang belum punya SDG;
 * mode "full" mengklasifikasi ulang semua karya.
 */
final class OrcidWorker
{
    public const BATCH = 5;

    public function __construct(private PDO $pdo, private ResearchStore $store, private SdgSettings $sdg, private HarvestQueue $queue)
    {
    }

    /**
     * Memajukan pekerjaan sampai selesai atau waktu habis.
     * @param callable(array):void $checkpoint dipanggil setelah setiap langkah tersimpan
     * @return bool true bila selesai
     */
    public function advance(array &$job, float $deadline, callable $checkpoint): bool
    {
        $orcid = (string) $job['identifier'];
        $sdgKey  = SdgSettings::keyFor($job);
        $version = $this->sdg->version($sdgKey);
        $p = &$job['progress'];
        $r = &$job['result'];
        $r += ['publications' => 0, 'classified' => 0, 'sdg_rows' => 0, 'authors' => 0, 'skipped_known' => 0, 'discovered' => 0];

        if (($p['stage'] ?? 'init') === 'init') {
            $init = OrcidSource::init($orcid);
            // Karya tanpa DOI tidak disimpan (keputusan Sciecola), jadi tidak ikut diproses.
            $stubs = array_values(array_filter($init['stubs'], static fn ($s) => !empty($s['doi'])));
            $rec = $this->store->store([
                'status'        => 'success',
                'api_version'   => $version,
                'orcid'         => $orcid,
                'personal_info' => $init['personal_info'],
                'total_works'   => $init['total_works'],
                'works_stubs'   => $stubs,
                'timestamp'     => date('c'),
            ], 'harvest:orcid_init:' . $orcid);
            $r['publications'] = (int) $rec['publications'];
            $p = [
                'stage'  => 'batch',
                'mode'   => $p['mode'] ?? 'new',
                'sdg_version' => $p['sdg_version'] ?? null,
                'offset' => 0,
                'total'  => count($stubs),
                'stubs'  => array_map(static fn ($s) => ['title' => $s['title'], 'doi' => $s['doi'], 'put_code' => $s['put_code']], $stubs),
            ];
            $checkpoint($job);
        }

        while ((int) $p['offset'] < (int) $p['total']) {
            if (microtime(true) > $deadline) {
                return false;
            }
            $offset = (int) $p['offset'];
            $slice  = array_slice((array) $p['stubs'], $offset, self::BATCH);
            if (($p['mode'] ?? 'new') !== 'full') {
                $known = $this->classifiedDois(array_column($slice, 'doi'));
                $before = count($slice);
                $slice = array_values(array_filter($slice, static fn ($s) => !isset($known[ResearchStore::normalizeDoi((string) $s['doi'])])));
                $r['skipped_known'] += $before - count($slice);
            }
            if ($slice !== []) {
                $works = OrcidSource::enrich($orcid, $slice);
                foreach ($works as &$w) {
                    $w += $this->sdg->classify($sdgKey, $w['title'], (string) $w['abstract']);
                }
                unset($w);
                $rec = $this->store->store([
                    'status'      => 'success',
                    'api_version' => $version,
                    'orcid'       => $orcid,
                    'works'       => $works,
                    'timestamp'   => date('c'),
                ], "harvest:orcid_batch:$orcid:$offset");
                $r['classified'] += count($works);
                $r['discovered'] += Discovery::fromWorks($this->pdo, $this->queue, $works, $orcid);
                $r['sdg_rows']   += (int) $rec['sdg_rows'];
                $r['authors']    += (int) $rec['authors'];
            }
            $p['offset'] = min((int) $p['total'], $offset + self::BATCH);
            $checkpoint($job);
        }

        $r['sdg_version'] = $version;
        $p['stage'] = 'done';
        unset($p['stubs']); // daftar stub tidak perlu disimpan setelah selesai
        return true;
    }

    /** @return array<string,true> DOI (baku) yang sudah punya klasifikasi SDG */
    private function classifiedDois(array $dois): array
    {
        $dois = array_values(array_unique(array_filter(array_map(static fn ($d) => ResearchStore::normalizeDoi((string) $d), $dois))));
        if ($dois === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT DISTINCT doi FROM work_sdgs WHERE doi IN (' . implode(',', array_fill(0, count($dois), '?')) . ')');
        $st->execute($dois);
        return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
    }
}
