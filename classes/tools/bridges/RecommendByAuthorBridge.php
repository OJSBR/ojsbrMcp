<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/RecommendByAuthorBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RecommendByAuthorBridge
 *
 * @brief recommendByAuthor (OJSBR rewrite): the "articles by the same author" list of an
 *  article, and recomputing it now.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class RecommendByAuthorBridge extends Bridge
{
    use RecommendationList;

    public const NS = 'APP\\plugins\\generic\\recommendByAuthor\\classes\\';

    public function folder(): string
    {
        return 'recommendByAuthor';
    }

    public function tools(): array
    {
        $args = ['properties' => ['submissionId' => ['type' => 'integer'], 'refresh' => ['type' => 'boolean', 'description' => 'Recompute the list now before reading it.']], 'required' => ['submissionId']];
        return [new ToolDefinition(
            'articles_by_same_author',
            'Articles by the same author',
            'recommendByAuthor: other published articles of the journal by the authors of an article (matched by normalised name or ORCID), as listed on the article page.',
            'ojsbr',
            $args,
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $a) => $this->list($ctx),
        )];
    }

    public function list(ToolContext $ctx): array
    {
        $storeClass = $this->requireClass(self::NS . 'RecommendationStore');
        $submission = $this->publishedOf($ctx);
        $plugin = $this->plugin();
        $store = new $storeClass();
        if ($ctx->boolArg('refresh')) {
            $indexClass = self::NS . 'AuthorIndex';
            $index = new $indexClass((bool) $plugin->getPluginSetting('matchByOrcid'));
            $store->enqueueOne($submission->getId(), $ctx->context()->getId());
            $store->indexPending($index);
            $ranking = $store->ranking($ctx->context()->getId(), (string) ($plugin->getPluginSetting('orderBy') ?: 'metric'), (int) ($plugin->getPluginSetting('rankingTtlHours') ?: 12));
            $store->refresh([$submission->getId()], $index, $ranking, (int) ($plugin->getPluginSetting('maxRecommendations') ?: 50));
        }
        $state = $store->stateOf($submission->getId());
        return [
            'submissionId' => $submission->getId(),
            'computedAt' => $state->computed_at ?? null,
            'total' => $store->total($submission->getId()),
            'items' => $this->describe($store->read($submission->getId(), 0, 50)),
        ];
    }
}
