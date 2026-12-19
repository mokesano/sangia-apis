<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;
use Sangia\Core\Modules\SangiaScore\SangiaScoreEngine;

class ImpactController extends BaseController
{
    public function calculate(): void
    {
        set_time_limit(60);
        ignore_user_abort(true);

        $body     = $this->jsonBody();
        $orcid    = $this->stringParam($body, 'orcid');
        $scopusId = $this->stringParam($body, 'scopus_id') ?: null;
        $social   = $this->arrayParam($body, 'social');
        $economic = $this->arrayParam($body, 'economic');
        $refresh  = filter_var($body['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $offset   = max(0, (int) ($body['offset']     ?? $_GET['offset']     ?? 0));
        $batch    = max(1, min(50, (int) ($body['batch_size'] ?? $_GET['batch_size'] ?? 20)));
        $weights  = $this->arrayParam($body, 'weights');

        // Sangia Sciecola supplies pre-fetched data from its DB to avoid redundant cURL
        $suppliedWorks  = $this->arrayParam($body, 'supplied_works');
        $suppliedPerson = $this->optionalArrayParam($body, 'supplied_person');
        $suppliedScopus = $this->optionalArrayParam($body, 'supplied_scopus');

        if (empty($orcid)) {
            Response::json(['status' => 'error', 'message' => 'orcid is required'], 400);
            return;
        }

        Response::json(
            (new SangiaScoreEngine())->calculate(
                $orcid, $scopusId, $social, $economic,
                $refresh, $batch, $offset, $weights,
                $suppliedWorks, $suppliedPerson, $suppliedScopus
            )
        );
    }
}
