<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;
use Sangia\Core\Modules\Trend\TrendAnalysisEngine;

class TrendController extends BaseController
{
    public function analyze(): void
    {
        set_time_limit(120);
        ignore_user_abort(true);

        $body = $this->jsonBody();

        $orcid          = $this->stringParam($body, 'orcid');
        $analysisType   = $this->stringParam($body, 'analysis_type', 'impact_trajectory');
        $timeRange      = $this->stringParam($body, 'time_range', '5y');
        $scopusId       = $this->stringParam($body, 'scopus_id') ?: null;
        $researcherName = $this->stringParam($body, 'researcher_name');
        $refresh        = filter_var($body['refresh']   ?? false, FILTER_VALIDATE_BOOLEAN);
        $suppliedWorks  = $this->arrayParam($body, 'supplied_works');
        $suppliedScopus = $this->optionalArrayParam($body, 'supplied_scopus');

        if (empty($orcid)) {
            Response::json(['status' => 'error', 'message' => 'orcid is required'], 400);
            return;
        }

        Response::json(
            (new TrendAnalysisEngine())->analyze(
                $orcid,
                $analysisType,
                $timeRange,
                $suppliedWorks,
                $scopusId,
                $suppliedScopus,
                $refresh,
                $researcherName
            )
        );
    }
}
