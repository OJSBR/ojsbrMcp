<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/StatsTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class StatsTools
 *
 * @brief The journal's statistics, from the core's own services: the editorial activity
 *  (Statistics > Editorial Activity) and the views and downloads of articles.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use PKP\security\Role;
use PKP\statistics\PKPStatisticsHelper;

class StatsTools
{
    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $dates = [
            'dateStart' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
            'dateEnd' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default yesterday.'],
        ];
        $roles = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR];
        return [
            new ToolDefinition(
                'get_editorial_stats',
                'Editorial activity',
                'Editorial activity of the journal in a period: submissions received, accepted, declined, published, days to first decision and to accept or decline, acceptance and rejection rates.',
                'stats',
                ['properties' => $dates + ['sectionIds' => ['type' => 'array', 'items' => ['type' => 'integer']]]],
                $roles,
                self::editorial(...),
            ),
            new ToolDefinition(
                'get_publication_stats',
                'Article views and downloads',
                'Views of abstracts and downloads of galleys in a period: the most read articles, or one article when submissionId is given.',
                'stats',
                ['properties' => $dates + [
                    'submissionId' => ['type' => 'integer'],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ]],
                $roles,
                self::publications(...),
            ),
        ];
    }

    /** @return array{0: string, 1: string} */
    protected static function period(ToolContext $ctx, string $defaultStart): array
    {
        $start = (string) ($ctx->arg('dateStart') ?: $defaultStart);
        $end = (string) ($ctx->arg('dateEnd') ?: date('Y-m-d', strtotime('yesterday')));
        foreach (['dateStart' => $start, 'dateEnd' => $end] as $name => $date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
                throw ToolError::invalid('invalid_argument', "\"{$name}\" must be a date YYYY-MM-DD.");
            }
        }
        if ($start > $end) {
            throw ToolError::invalid('invalid_argument', 'dateStart is after dateEnd.');
        }
        return [$start, $end];
    }

    public static function editorial(ToolContext $ctx, array $args): array
    {
        [$start, $end] = self::period($ctx, date('Y-01-01'));
        $params = ['contextIds' => [$ctx->context()->getId()], 'dateStart' => $start, 'dateEnd' => $end];
        if ($sections = $ctx->intList('sectionIds')) {
            $params['sectionIds'] = $sections;
        }
        $items = [];
        foreach (app()->get('editorialStats')->getOverview($params) as $item) {
            $items[] = ['key' => $item['key'], 'name' => __($item['name']), 'value' => $item['value']];
        }
        return ['dateStart' => $start, 'dateEnd' => $end, 'stats' => $items];
    }

    public static function publications(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        [$start, $end] = self::period($ctx, PKPStatisticsHelper::STATISTICS_EARLIEST_DATE);
        $service = app()->get('publicationStats'); /** @var \PKP\services\PKPStatsPublicationService $service */
        if ($submissionId = $ctx->intArg('submissionId')) {
            $ctx->submissionId = $submissionId;
            $submission = $ctx->session->requireSubmission($context, $submissionId);
            $byType = $service->getTotalsByType($submission->getId(), $context->getId(), $start, $end);
            return ['dateStart' => $start, 'dateEnd' => $end, 'submissionId' => $submission->getId(), 'abstractViews' => $byType['abstract'], 'pdfDownloads' => $byType['pdf'], 'htmlViews' => $byType['html'], 'otherDownloads' => $byType['other']];
        }
        $params = [
            'contextIds' => [$context->getId()],
            'dateStart' => $start,
            'dateEnd' => $end,
            'count' => min(100, max(1, $ctx->intArg('count', 10))),
            'offset' => 0,
            'orderDirection' => PKPStatisticsHelper::STATISTICS_ORDER_DESC,
        ];
        $items = [];
        foreach ($service->getTotals($params) as $row) {
            $byType = $service->getTotalsByType((int) $row->submission_id, $context->getId(), $start, $end);
            $submission = \APP\facades\Repo::submission()->get((int) $row->submission_id);
            $items[] = [
                'submissionId' => (int) $row->submission_id,
                'title' => $submission ? Formatter::localized($submission->getCurrentPublication()?->getData('title'), $submission->getData('locale')) : null,
                'total' => (int) $row->metric,
                'abstractViews' => $byType['abstract'],
                'pdfDownloads' => $byType['pdf'],
                'htmlViews' => $byType['html'],
                'otherDownloads' => $byType['other'],
            ];
        }
        return ['dateStart' => $start, 'dateEnd' => $end, 'items' => $items];
    }
}
