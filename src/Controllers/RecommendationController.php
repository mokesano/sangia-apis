<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;
use Sangia\Core\Modules\Recommendation\PolicyRecommendationEngine;

class RecommendationController extends BaseController
{
    public function policy(): void
    {
        set_time_limit(30);

        $body = $this->jsonBody();

        $stakeholderType   = $this->stringParam($body, 'stakeholder_type', 'government');
        $domain            = $this->stringParam($body, 'domain', 'general');
        $timeHorizon       = $this->stringParam($body, 'time_horizon', 'medium');
        $region            = $this->stringParam($body, 'region');
        $researchLandscape = $this->arrayParam($body, 'research_landscape');

        Response::json(
            (new PolicyRecommendationEngine())->generate(
                $stakeholderType,
                $domain,
                $timeHorizon,
                $region,
                $researchLandscape
            )
        );
    }
}
