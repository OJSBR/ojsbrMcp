<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ReviewerDirectoryBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewerDirectoryBridge
 *
 * @brief reviewerDirectory: the reviewer pool with workload, history and rates, its summary
 *  indices, and the roster (nominata) of a period or issue, from the plugin's own classes.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class ReviewerDirectoryBridge extends Bridge
{
    public const NS = 'APP\\plugins\\generic\\reviewerDirectory\\classes\\';

    public function folder(): string
    {
        return 'reviewerDirectory';
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'reviewer_directory_search',
                'Reviewer directory',
                'reviewerDirectory: reviewers of the journal with situation (overdue, busy, reviewing, recent, idle, new), active and completed reviews, acceptance and on-time rates, average days, rating, interests, ORCID, country. Filters and sorting as on the directory page; 30 per page.',
                'ojsbr',
                ['properties' => [
                    'group' => ['type' => 'string', 'enum' => ['available', 'reviewing', 'overdue', 'recent', 'never', 'withoutOrcid']],
                    'situations' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['overdue', 'busy', 'reviewing', 'recent', 'idle', 'new']]],
                    'countries' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'ISO 3166-1 alpha-2.'],
                    'interest' => ['type' => 'string'],
                    'orcid' => ['type' => 'string', 'enum' => ['with', 'without', 'verified']],
                    'minCompleted' => ['type' => 'integer'],
                    'monthsIdle' => ['type' => 'integer'],
                    'minRating' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 5],
                    'searchPhrase' => ['type' => 'string'],
                    'orderBy' => ['type' => 'string', 'enum' => ['name', 'completed', 'active', 'overdue', 'acceptance', 'onTime', 'averageDays', 'recent', 'requests', 'rating', 'lastAssigned', 'lastCompleted']],
                    'orderDirection' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
                    'page' => ['type' => 'integer', 'minimum' => 1],
                ]],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->search($ctx, $args),
            ),
            new ToolDefinition(
                'reviewer_roster',
                'Reviewer roster',
                'reviewerDirectory: the reviewers who completed reviews in a period or for an issue (the roster, "nominata", journals publish to thank them), with how many reviews each.',
                'ojsbr',
                ['properties' => [
                    'dateFrom' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default 1 January of this year.'],
                    'dateTo' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default today.'],
                    'issueId' => ['type' => 'integer', 'description' => 'Reviewers of the articles of this issue instead of a period.'],
                ]],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->roster($ctx, $args),
            ),
        ];
    }

    public function search(ToolContext $ctx, array $args): array
    {
        $statsClass = $this->requireClass(self::NS . 'ReviewerStats');
        $filtersClass = self::NS . 'DirectoryFilters';
        $stats = new $statsClass($ctx->context(), Application::get()->getRequest());
        $reviewers = $stats->getReviewers();
        $filters = $filtersClass::fromQuery(array_map(fn ($v) => is_array($v) ? implode(',', $v) : $v, $ctx->args));
        $listed = $filters->sort($filters->apply($reviewers));
        $situations = array_fill_keys($statsClass::SITUATIONS, 0);
        foreach ($filters->apply($reviewers, true, false) as $reviewer) {
            $situations[$reviewer['situation']]++;
        }
        $total = count($listed);
        $lastPage = max(1, (int) ceil($total / 30));
        $page = min($filters->page, $lastPage);
        return [
            'indices' => $statsClass::getIndices($filters->apply($reviewers, false, true)),
            'situationCounts' => $situations,
            'total' => $total,
            'page' => $page,
            'lastPage' => $lastPage,
            'rows' => array_values(array_slice($listed, ($page - 1) * 30, 30)),
        ];
    }

    public function roster(ToolContext $ctx, array $args): array
    {
        $class = $this->requireClass(self::NS . 'Roster');
        $from = (string) ($ctx->arg('dateFrom') ?: date('Y-01-01'));
        $to = (string) ($ctx->arg('dateTo') ?: date('Y-m-d'));
        foreach ([$from, $to] as $date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw ToolError::invalid('invalid_argument', 'Dates must be YYYY-MM-DD.');
            }
        }
        $roster = (new $class($ctx->context()))->get($from, $to, (int) $ctx->intArg('issueId', 0));
        return ['dateFrom' => $from, 'dateTo' => $to, 'issueId' => $ctx->intArg('issueId'), 'roster' => $roster];
    }
}
