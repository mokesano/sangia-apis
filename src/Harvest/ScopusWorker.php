<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Sangia\Core\Modules\Scopus\ScopusModule;

/**
 * Pekerjaan "scopus_author": semua karya satu Scopus Author ID (Scopus Search AU-ID, 25 per halaman)
 * disimpan ke publications dan ditautkan ke peneliti pemiliknya (researchers.scopus_id).
 *
 *   - DOI yang belum ada: metadata Crossref + abstrak (OrcidSource::enrich) → klasifikasi SDG
 *     (SdgSettings) → publications, publication_authors, work_sdgs; ORCID rekan penulis → Discovery.
 *   - DOI yang sudah ada: hanya ditautkan ke pemilik (tanpa klasifikasi ulang).
 *   - Karya Scopus tanpa DOI tidak disimpan (aturan Sciecola).
 *
 * Dijadwalkan harvester untuk setiap peneliti ber-scopus_id (Harvester::scheduleScopus) dan bisa
 * diminta pengguna API. progress_json: {start, total, orcid}.
 */
final class ScopusWorker
{
    private const PAGE = 25;

    public function __construct(private PDO $pdo, private ResearchStore $store, private SdgSettings $sdg, private HarvestQueue $queue)
    {
    }

    public function advance(array &$job, float $deadline, callable $checkpoint): bool
    {
        $sid = (string) $job['identifier'];
        $p = &$job['progress'];
        $r = &$job['result'];
        $r += ['publications' => 0, 'linked' => 0, 'classified' => 0, 'sdg_rows' => 0, 'no_doi' => 0, 'discovered' => 0];
        $key = SdgSettings::keyFor($job);
        $version = $this->sdg->version($key);

        if (!array_key_exists('orcid', $p)) {
            $st = $this->pdo->prepare('SELECT orcid FROM researchers WHERE scopus_id = ? ORDER BY updated_at DESC LIMIT 1');
            $st->execute([$sid]);
            $p['orcid'] = ($o = $st->fetchColumn()) ? strtoupper((string) $o) : null;
            $p['start'] = 0;
        }
        $owner = $p['orcid'] ?? null;
        $mod = new ScopusModule();

        while (microtime(true) < $deadline - 10) {
            $res = $mod->searchAuthorWorks($sid, (int) $p['start'], self::PAGE);
            if (($res['status'] ?? '') !== 'success') {
                $code = (int) ($res['code'] ?? 0);
                if ($code === 404 && (int) $p['start'] > 0) {
                    $p['total'] = (int) $p['start'];
                    break; // halaman habis
                }
                throw new \RuntimeException('Scopus: ' . ($res['message'] ?? 'HTTP ' . $code));
            }
            $p['total'] = (int) $res['total'];
            $items = (array) $res['items'];
            if ($items === []) {
                $p['total'] = (int) $p['start'];
                break;
            }
            $dois = [];
            foreach ($items as $it) {
                $d = ResearchStore::normalizeDoi((string) ($it['doi'] ?? ''));
                if ($d === '') {
                    $r['no_doi']++;
                    continue;
                }
                $dois[$d] = $it;
            }
            $known = $this->existing(array_keys($dois));
            $link = [];
            $new = [];
            foreach ($dois as $d => $it) {
                if (isset($known[$d])) {
                    $link[] = ['doi' => $d, 'title' => $it['title']];
                } else {
                    $new[] = ['doi' => $d, 'title' => $it['title'], 'put_code' => null, 'scopus' => $it];
                }
            }
            if ($link !== [] && $owner !== null) {
                $this->store->storeWorks($link, $owner, $version, false);
                $r['linked'] += count($link);
            }
            if ($new !== []) {
                $works = OrcidSource::enrich('', $new);
                foreach ($works as $i => &$w) {
                    $sc = $new[$i]['scopus'];
                    unset($w['found']);
                    $w['journal']   = $w['journal'] ?: $sc['journal'];
                    $w['volume']    = $w['volume'] ?: (string) ($sc['volume'] ?? '');
                    $w['issue']     = $w['issue'] ?: (string) ($sc['issue'] ?? '');
                    $w['pages']     = $w['pages'] ?: (string) ($sc['pages'] ?? '');
                    $w['year']      = $w['year'] ?: ($sc['year'] ?: null);
                    $w['work_type'] = $w['work_type'] ?: $sc['document_type'];
                    $w['cited_by_count'] = max((int) ($w['cited_by_count'] ?? 0), (int) $sc['cited_by_count']);
                    $w['harvest_origin'] = 'scopus_author';
                    $w += $this->sdg->classify($key, (string) $w['title'], (string) $w['abstract']);
                }
                unset($w);
                $rec = $this->store->storeWorks($works, $owner, $version);
                $r['publications'] += (int) $rec['publications'];
                $r['classified']   += count($works);
                $r['sdg_rows']     += (int) $rec['sdg_rows'];
                $r['discovered']   += Discovery::fromWorks($this->pdo, $this->queue, $works, $owner);
            }
            $p['start'] = (int) $p['start'] + count($items);
            $checkpoint($job);
            if ((int) $p['start'] >= (int) $p['total']) {
                break;
            }
        }
        $done = isset($p['total']) && (int) $p['start'] >= (int) $p['total'];
        // progres seragam untuk pemantauan (offset/total)
        $p['offset'] = (int) $p['start'];
        return $done;
    }

    /** @return array<string,true> */
    private function existing(array $dois): array
    {
        if ($dois === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT doi FROM publications WHERE doi IN (' . implode(',', array_fill(0, count($dois), '?')) . ')');
        $st->execute($dois);
        return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
    }
}
