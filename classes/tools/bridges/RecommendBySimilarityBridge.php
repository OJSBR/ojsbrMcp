<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/RecommendBySimilarityBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RecommendBySimilarityBridge
 *
 * @brief recommendBySimilarity (OJSBR rewrite): the "similar articles" of an article with the
 *  terms that drove the match, recomputing it now, and a live similarity query (useful to look
 *  for related or duplicate work before a decision).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class RecommendBySimilarityBridge extends Bridge
{
    use RecommendationList;

    public const NS = 'APP\\plugins\\generic\\recommendBySimilarity\\classes\\';

    public function folder(): string
    {
        return 'recommendBySimilarity';
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'similar_articles',
            'Similar articles',
            'recommendBySimilarity: published articles of the journal similar to an article (any submission, also one in review: live=true), with the terms used, as the plugin computes them.',
            'ojsbr',
            ['properties' => [
                'submissionId' => ['type' => 'integer'],
                'live' => ['type' => 'boolean', 'description' => 'Compute now from the submission\'s keywords and title instead of reading the stored list (works for unpublished submissions too).'],
                'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], 'required' => ['submissionId']],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $a) => $this->list($ctx),
        )];
    }

    public function list(ToolContext $ctx): array
    {
        $storeClass = $this->requireClass(self::NS . 'RecommendationStore');
        $finderClass = self::NS . 'SimilarityFinder';
        $submission = $this->publishedOf($ctx);
        $count = min(50, max(1, $ctx->intArg('count', 10)));
        $finder = new $finderClass();
        if ($ctx->boolArg('live')) {
            $phrase = $finder->searchPhrase($submission->getId());
            $ids = $finder->find($submission->getId(), $ctx->context()->getId(), $finder->terms($phrase), $count);
            return ['submissionId' => $submission->getId(), 'live' => true, 'searchPhrase' => $phrase, 'items' => $this->describe($ids)];
        }
        $store = new $storeClass();
        $state = $store->stateOf($submission->getId());
        return [
            'submissionId' => $submission->getId(),
            'computedAt' => $state->computed_at ?? null,
            'searchPhrase' => $state->search_phrase ?? null,
            'total' => $store->total($submission->getId()),
            'items' => $this->describe($store->read($submission->getId(), 0, $count)),
        ];
    }
}
