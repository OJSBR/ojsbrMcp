<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/VisitorMapBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class VisitorMapBridge
 *
 * @brief visitorMap: accesses to the journal per country, from the plugin's aggregated tables
 *  (fed by OJS's geographic statistics), with or without its scraper filter; and running the
 *  aggregation now.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class VisitorMapBridge extends Bridge
{
    public const NS = 'APP\\plugins\\blocks\\visitorMap\\classes\\';

    public function folder(): string
    {
        return 'visitorMap';
    }

    public function category(): string
    {
        return 'blocks';
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'visitors_by_country',
                'Accesses by country',
                'visitorMap: accesses to the journal per country in a period, total or unique, with the plugin\'s scraper filter applied unless clean=false.',
                'ojsbr',
                ['properties' => [
                    'dateFrom' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default 30 days ago.'],
                    'dateTo' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default yesterday.'],
                    'unique' => ['type' => 'boolean', 'description' => 'Unique accesses. Default true.'],
                    'clean' => ['type' => 'boolean', 'description' => 'Apply the scraper filter. Default true.'],
                    'excludedCountries' => ['type' => 'array', 'items' => ['type' => 'string']],
                ]],
                ToolRegistry::EDITORS,
                fn (ToolContext $ctx, array $args) => $this->byCountry($ctx),
            ),
            new ToolDefinition(
                'visitor_map_aggregate',
                'Update visitor map',
                'visitorMap: run the aggregation of the access statistics now (it also runs every hour).',
                'ojsbr',
                ['properties' => []],
                ToolRegistry::MANAGERS,
                fn (ToolContext $ctx, array $args) => $this->aggregate($ctx),
                write: true,
            ),
        ];
    }

    public function byCountry(ToolContext $ctx): array
    {
        $class = $this->requireClass(self::NS . 'Repository');
        $from = (string) ($ctx->arg('dateFrom') ?: date('Y-m-d', strtotime('-30 days')));
        $to = (string) ($ctx->arg('dateTo') ?: date('Y-m-d', strtotime('yesterday')));
        foreach ([$from, $to] as $date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw ToolError::invalid('invalid_argument', 'Dates must be YYYY-MM-DD.');
            }
        }
        $rows = (new $class())->byCountry($ctx->context()->getId(), $from, $to, $ctx->boolArg('unique', true), array_map('strtoupper', (array) $ctx->arg('excludedCountries', [])), $ctx->boolArg('clean', true));
        return ['dateFrom' => $from, 'dateTo' => $to, 'countries' => $rows];
    }

    public function aggregate(ToolContext $ctx): array
    {
        $class = $this->requireClass(self::NS . 'Aggregator');
        if (!$ctx->confirmed()) {
            return $ctx->preview('Aggregate the access statistics for the visitor map now (up to 15 seconds; the hourly task continues the rest).', []);
        }
        $ctx->progress(0, null, 'Aggregating');
        return ['applied' => true, 'finished' => (new $class())->run(15.0)];
    }
}
