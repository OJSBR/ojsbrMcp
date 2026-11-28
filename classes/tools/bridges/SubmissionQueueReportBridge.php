<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/SubmissionQueueReportBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionQueueReportBridge
 *
 * @brief ojsbrSubmissionQueueReport: the editorial queue report (the dashboard lists with
 *  their numbers, one main situation per submission, editors, reviewers and deadlines),
 *  built by the plugin's own QueueReport with the account's scope.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class SubmissionQueueReportBridge extends Bridge
{
    public const NS = 'APP\\plugins\\generic\\ojsbrSubmissionQueueReport\\classes\\';

    public function folder(): string
    {
        return 'ojsbrSubmissionQueueReport';
    }

    public function tools(): array
    {
        $filters = [
            'views' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Dashboard lists (e.g. active, needs-editor, reviews-overdue); default active.'],
            'mainSituations' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Main situations (declined, published, scheduled, needs-editor, production, copyediting, revisions-submitted, revisions-requested, reviews-overdue, reviews-submitted, awaiting-reviews, needs-reviews, review-other, submission).'],
            'sectionIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'issueIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'stageIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'assignedTo' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Editor user IDs (managers only).'],
            'daysInactive' => ['type' => 'integer'],
            'searchPhrase' => ['type' => 'string'],
            'dateFrom' => ['type' => 'string', 'description' => 'Submitted from YYYY-MM-DD.'],
            'dateTo' => ['type' => 'string'],
            'orderBy' => ['type' => 'string', 'enum' => ['id', 'dateSubmitted', 'lastActivity']],
            'orderDirection' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
        ];
        return [
            new ToolDefinition(
                'queue_report_summary',
                'Queue report: totals',
                'ojsbrSubmissionQueueReport: the totals of every dashboard list and of each main situation (which add up to the total), for the filters given.',
                'ojsbr',
                ['properties' => $filters],
                ToolRegistry::EDITORS,
                fn (ToolContext $ctx, array $args) => $this->summary($ctx, $args),
            ),
            new ToolDefinition(
                'queue_report_rows',
                'Queue report: rows',
                'ojsbrSubmissionQueueReport: a page (30) of the report table: main situation, lists, stage, editors, current round with reviewers and deadlines, last decision, days without activity.',
                'ojsbr',
                ['properties' => $filters + ['page' => ['type' => 'integer', 'minimum' => 1]]],
                ToolRegistry::EDITORS,
                fn (ToolContext $ctx, array $args) => $this->rows($ctx, $args),
            ),
        ];
    }

    protected function report(ToolContext $ctx): array
    {
        $class = $this->requireClass(self::NS . 'QueueReport');
        $filtersClass = self::NS . 'ReportFilters';
        $context = $ctx->context();
        $roles = array_values(array_intersect($class::EDITORIAL_ROLES, $ctx->session->rolesIn($context->getId())));
        $report = new $class($context, $ctx->session->user, $roles);
        $filters = $filtersClass::fromQuery($ctx->args, $report->getAllowedIds() + [
            'views' => array_keys($report->getViews()),
            'canFilterAssignedTo' => $report->canAccessAll(),
        ]);
        if (!$filters->views && $report->getDefaultViewId()) {
            $filters->views = [$report->getDefaultViewId()];
        }
        return [$report, $filters];
    }

    public function summary(ToolContext $ctx, array $args): array
    {
        [$report, $filters] = $this->report($ctx);
        $main = $report->getMainSituationCounts($filters);
        return [
            'views' => $filters->views,
            'viewCounts' => $report->getViewCounts($filters),
            'mainSituationCounts' => $main,
            'total' => array_sum($filters->mainSituations ? array_intersect_key($main, array_flip($filters->mainSituations)) : $main),
            'seesAllSubmissions' => $report->canAccessAll(),
        ];
    }

    public function rows(ToolContext $ctx, array $args): array
    {
        [$report, $filters] = $this->report($ctx);
        $main = $report->getMainSituationCounts($filters);
        $total = array_sum($filters->mainSituations ? array_intersect_key($main, array_flip($filters->mainSituations)) : $main);
        $lastPage = max(1, (int) ceil($total / 30));
        $filters->page = min($filters->page, $lastPage);
        $page = $report->getPage($filters, ($filters->page - 1) * 30, 30);
        $rowsClass = self::NS . 'ReportRows';
        $rows = (new $rowsClass($ctx->context(), Application::get()->getRequest(), $report))->build($page, $report->getViewsOf(array_keys($page)));
        return ['total' => $total, 'page' => $filters->page, 'lastPage' => $lastPage, 'rows' => $rows];
    }
}
