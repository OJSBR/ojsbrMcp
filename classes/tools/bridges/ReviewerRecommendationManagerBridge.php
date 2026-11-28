<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ReviewerRecommendationManagerBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewerRecommendationManagerBridge
 *
 * @brief reviewerRecommendationManager: the reviewer recommendations the journal offers (its
 *  own labels, order, which are off) and how often each was used, so an agent reads reviews
 *  with the journal's words.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ReviewTools;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class ReviewerRecommendationManagerBridge extends Bridge
{
    public function folder(): string
    {
        return 'reviewerRecommendationManager';
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'reviewer_recommendation_options',
            'Reviewer recommendation options',
            'reviewerRecommendationManager: the recommendations reviewers of this journal can choose, with the journal\'s labels, order, which are off, and how many reviews used each.',
            'ojsbr',
            ['properties' => []],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $args) => $this->options($ctx),
        )];
    }

    public function options(ToolContext $ctx): array
    {
        $plugin = $this->plugin();
        $contextId = $ctx->context()->getId();
        $usage = $plugin::getUsageCounts($contextId);
        $items = [];
        foreach ($plugin::getRecommendationKeyMap() as $code => $key) {
            $items[] = [
                'code' => (int) $code,
                'name' => ReviewTools::RECOMMENDATIONS[(int) $code] ?? (string) $code,
                'originalLabel' => $plugin->getOriginalLabel($key),
                'customLabels' => $plugin->getCustomLabels($contextId, (int) $code) ?: null,
                'enabled' => $plugin->isRecommendationEnabled($contextId, (int) $code),
                'order' => $plugin->getRecommendationOrder($contextId, (int) $code),
                'used' => $usage[$code] ?? 0,
            ];
        }
        usort($items, fn ($a, $b) => $a['order'] <=> $b['order']);
        return ['options' => $items];
    }
}
