<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;
use Sangia\Core\Modules\Citation\CitationBatchModule;
use Sangia\Core\Modules\Citation\CitationModule;

class CitationController extends BaseController
{
    /**
     * GET /api/v1/citation/doi — kutipan & referensi satu DOI dari semua sumber (halaman artikel).
     * limit=0: semua pengutip (dipaginasi; sisa OpenAlex lewat openalex_next_cursor).
     */
    public function doi(): void
    {
        // Sumber dipanggil bersamaan per putaran, bukan berurutan
        set_time_limit(90);
        ignore_user_abort(true);

        $doi     = $this->stringParam($_GET, 'doi');
        $limit   = min(200, max(0, (int) ($_GET['limit'] ?? 15)));

        if (empty($doi)) {
            Response::json(['status' => 'error', 'message' => 'doi is required'], 400);
        }

        Response::json((new CitationModule())->getCitations($doi, $limit));
    }

    /**
     * POST /api/v1/citation/batch — jumlah kutipan, referensi, dan pengutip untuk ≤50 DOI
     * (OpenAlex + Crossref). Body: {"dois": [...], "references": true, "citing": true}
     * Pengutip: halaman pertama (200) + citing_next_cursor per DOI; lanjutkan lewat citing().
     */
    public function batch(): void
    {
        set_time_limit(90);
        ignore_user_abort(true);

        $body = $this->jsonBody();
        $dois = $this->arrayParam($body, 'dois');
        if ($dois === []) {
            Response::json(['status' => 'error', 'code' => 400, 'message' => 'dois is required (array of 1–' . CitationBatchModule::MAX_DOIS . ' DOIs)'], 400);
        }
        if (count($dois) > CitationBatchModule::MAX_DOIS) {
            Response::json(['status' => 'error', 'code' => 400, 'message' => 'at most ' . CitationBatchModule::MAX_DOIS . ' DOIs per request'], 400);
        }

        Response::json((new CitationBatchModule())->getBatch(array_values($dois), [
            'references'   => filter_var($body['references'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'citing'       => filter_var($body['citing'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ]));
    }

    /**
     * GET /api/v1/citation/citing?doi=…[&openalex_id=W…][&cursor=…][&pages=5]
     * Halaman lanjutan pengutip (OpenAlex, 200 per halaman, sampai `pages` halaman).
     */
    public function citing(): void
    {
        set_time_limit(120);
        ignore_user_abort(true);

        $doi = $this->stringParam($_GET, 'doi');
        if ($doi === '') {
            Response::json(['status' => 'error', 'code' => 400, 'message' => 'doi is required'], 400);
        }
        Response::json((new CitationBatchModule())->getCiting(
            $doi,
            $this->stringParam($_GET, 'openalex_id') ?: null,
            $this->stringParam($_GET, 'cursor') ?: '*',
            (int) ($_GET['pages'] ?? 5)
        ));
    }
}
