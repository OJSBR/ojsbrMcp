<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/MostReadBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class MostReadBridge
 *
 * @brief mostRead: the most read articles of the block's period, as the block lists them.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use PKP\facades\Locale;

class MostReadBridge extends Bridge
{
    public function folder(): string
    {
        return 'mostRead';
    }

    public function category(): string
    {
        return 'blocks';
    }

    public function settings(): array
    {
        return [
            'mostReadDays' => ['type' => 'string', 'description' => 'Period in days (max 3650).'],
            'mostReadCount' => ['type' => 'string', 'description' => 'How many articles (max 50).'],
        ];
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'most_read_articles',
            'Most read articles',
            'mostRead: the most read articles of the journal in the block\'s period (file downloads), as the sidebar block lists them. "refresh" clears the block\'s cache first.',
            'ojsbr',
            ['properties' => ['locale' => ['type' => 'string'], 'refresh' => ['type' => 'boolean']]],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $args) => $this->list($ctx),
        )];
    }

    public function list(ToolContext $ctx): array
    {
        $plugin = $this->plugin();
        $contextId = $ctx->context()->getId();
        if ($ctx->boolArg('refresh')) {
            $plugin->clearCache($contextId);
        }
        $locale = (string) ($ctx->arg('locale') ?: Locale::getLocale());
        return [
            'days' => (int) ($plugin->getSetting($contextId, 'mostReadDays') ?: 7),
            'locale' => $locale,
            'items' => array_values(array_map(fn ($row) => (array) $row, $plugin->loadMostRead($contextId, $locale))),
        ];
    }
}
