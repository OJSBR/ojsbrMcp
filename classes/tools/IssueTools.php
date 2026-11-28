<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/IssueTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueTools
 *
 * @brief Issues: listing, table of contents, creating and publishing. Changing issues is for
 *  journal managers, as in the core's issue grid (IssueGridHandler).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\facades\Repo;
use APP\issue\Issue;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Submission;
use PKP\core\Core;
use PKP\observers\events\MetadataChanged;
use PKP\plugins\Hook;

class IssueTools
{
    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $issueId = ['type' => 'integer', 'description' => 'Issue ID (list_issues).'];
        return [
            new ToolDefinition(
                'list_issues',
                'List issues',
                'Issues of the journal (published, future or both), newest first, with volume, number, year, title and dates.',
                'issues',
                ['properties' => [
                    'published' => ['type' => 'boolean', 'description' => 'true: published only; false: future issues only; omitted: both.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ]],
                ToolRegistry::EDITORS,
                self::listIssues(...),
            ),
            new ToolDefinition(
                'get_issue',
                'Issue table of contents',
                'An issue with its table of contents: sections and, in each, the articles (submission ID, title, authors, pages, status).',
                'issues',
                ['properties' => ['issueId' => $issueId], 'required' => ['issueId']],
                ToolRegistry::EDITORS,
                self::getIssue(...),
            ),
            new ToolDefinition(
                'create_issue',
                'Create issue',
                'Create a future (unpublished) issue.',
                'issues',
                ['properties' => [
                    'volume' => ['type' => 'integer'],
                    'number' => ['type' => 'string'],
                    'year' => ['type' => 'integer'],
                    'title' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => title.'],
                    'description' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    'showVolume' => ['type' => 'boolean'],
                    'showNumber' => ['type' => 'boolean'],
                    'showYear' => ['type' => 'boolean'],
                    'showTitle' => ['type' => 'boolean'],
                    'datePublished' => ['type' => 'string', 'description' => 'Planned date YYYY-MM-DD.'],
                ]],
                ToolRegistry::MANAGERS,
                self::createIssue(...),
                write: true,
            ),
            new ToolDefinition(
                'publish_issue',
                'Publish issue',
                'Publish a future issue: it becomes the current issue and every article scheduled in it goes online. Readers are not notified by this tool.',
                'issues',
                ['properties' => ['issueId' => $issueId], 'required' => ['issueId']],
                ToolRegistry::MANAGERS,
                self::publishIssue(...),
                write: true,
                destructive: true,
            ),
        ];
    }

    protected static function issueSummary(Issue $issue): array
    {
        return array_filter([
            'issueId' => $issue->getId(),
            'identification' => $issue->getIssueIdentification(),
            'volume' => $issue->getVolume(),
            'number' => $issue->getNumber(),
            'year' => $issue->getYear(),
            'title' => Formatter::multilingual($issue->getData('title')),
            'published' => (bool) $issue->getData('published'),
            'current' => (bool) $issue->getData('current'),
            'datePublished' => $issue->getData('datePublished'),
            'urlPath' => $issue->getData('urlPath'),
        ], fn ($v) => $v !== null && $v !== '');
    }

    protected static function issue(ToolContext $ctx): Issue
    {
        $issue = Repo::issue()->get($ctx->requireInt('issueId'), $ctx->context()->getId());
        if (!$issue) {
            throw ToolError::notFound('Issue');
        }
        return $issue;
    }

    public static function listIssues(ToolContext $ctx, array $args): array
    {
        $collector = Repo::issue()->getCollector()->filterByContextIds([$ctx->context()->getId()]);
        if ($ctx->arg('published') !== null) {
            $collector->filterByPublished($ctx->boolArg('published'));
        }
        $total = $collector->getCount();
        $count = min(100, max(1, $ctx->intArg('count', 20)));
        $issues = $collector->orderBy($collector::ORDERBY_SEQUENCE)->limit($count)->offset(max(0, $ctx->intArg('offset', 0)))->getMany();
        return ['itemsMax' => $total, 'items' => array_values(array_map(self::issueSummary(...), $issues->all()))];
    }

    public static function getIssue(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $issue = self::issue($ctx);
        $sections = Formatter::sectionTitles($context);
        $submissions = Repo::submission()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByIssueIds([$issue->getId()])
            ->filterByStatus([Submission::STATUS_PUBLISHED, Submission::STATUS_SCHEDULED])
            ->orderBy(\APP\submission\Collector::ORDERBY_SEQUENCE, \APP\submission\Collector::ORDER_DIR_ASC)
            ->getMany();
        $toc = [];
        foreach ($submissions as $submission) {
            foreach ($submission->getData('publications') as $publication) {
                if ((int) $publication->getData('issueId') !== $issue->getId() || !in_array((int) $publication->getData('status'), [Submission::STATUS_PUBLISHED, Submission::STATUS_SCHEDULED], true)) {
                    continue;
                }
                $sectionId = (int) $publication->getData('sectionId');
                $toc[$sectionId]['section'] ??= $sections[$sectionId] ?? null;
                $toc[$sectionId]['articles'][] = array_filter([
                    'submissionId' => $submission->getId(),
                    'publicationId' => $publication->getId(),
                    'title' => Formatter::localized($publication->getData('title'), $submission->getData('locale')),
                    'authors' => implode('; ', array_map(fn ($a) => $a->getFullName(false), iterator_to_array($publication->getData('authors') ?? []))),
                    'pages' => $publication->getData('pages'),
                    'status' => Formatter::statusName((int) $publication->getData('status')),
                    'doi' => $publication->getDoi(),
                ], fn ($v) => $v !== null && $v !== '');
            }
        }
        return self::issueSummary($issue) + ['tableOfContents' => array_values($toc)];
    }

    public static function createIssue(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $data = ['journalId' => $context->getId(), 'published' => 0];
        foreach (['volume' => 'int', 'number' => 'string', 'year' => 'int'] as $field => $type) {
            if ($ctx->arg($field) !== null) {
                $data[$field] = $type === 'int' ? (int) $ctx->arg($field) : (string) $ctx->arg($field);
            }
        }
        foreach (['title', 'description'] as $field) {
            if (is_array($ctx->arg($field))) {
                $data[$field] = $ctx->arg($field);
            }
        }
        foreach (['showVolume', 'showNumber', 'showYear', 'showTitle'] as $field) {
            $data[$field] = $ctx->boolArg($field, match ($field) {
                'showVolume' => isset($data['volume']),
                'showNumber' => isset($data['number']),
                'showYear' => isset($data['year']),
                'showTitle' => isset($data['title']),
            }) ? 1 : 0;
        }
        if (!$data['showVolume'] && !$data['showNumber'] && !$data['showYear'] && !$data['showTitle']) {
            throw ToolError::invalid('missing_identification', 'Give at least a volume, number, year or title.');
        }
        if ($ctx->arg('datePublished') !== null) {
            $data['datePublished'] = (string) $ctx->arg('datePublished');
        }
        $errors = Repo::issue()->validate(null, $data, $context->getSupportedFormLocales(), $context->getPrimaryLocale());
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the issue: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Create a future issue.', $data);
        }
        $issueId = Repo::issue()->add(Repo::issue()->newDataObject($data));
        return ['applied' => true] + self::issueSummary(Repo::issue()->get($issueId));
    }

    public static function publishIssue(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $issue = self::issue($ctx);
        if ($issue->getData('published')) {
            throw ToolError::invalid('already_published', 'This issue is already published.');
        }
        $scheduled = Repo::submission()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByIssueIds([$issue->getId()])
            ->filterByStatus([Submission::STATUS_SCHEDULED, Submission::STATUS_PUBLISHED])
            ->getMany();
        $articles = [];
        foreach ($scheduled as $submission) {
            foreach ($submission->getData('publications') as $publication) {
                if ((int) $publication->getData('status') === Submission::STATUS_SCHEDULED && (int) $publication->getData('issueId') === $issue->getId()) {
                    $articles[] = ['submissionId' => $submission->getId(), 'title' => Formatter::localized($publication->getData('title'), $submission->getData('locale'))];
                }
            }
        }
        $plan = ['issue' => self::issueSummary($issue), 'articlesGoingOnline' => $articles, 'becomesCurrentIssue' => true];
        if (!$ctx->confirmed()) {
            return $ctx->preview('Publish ' . $issue->getIssueIdentification() . ' with ' . count($articles) . ' scheduled article(s).', $plan);
        }

        // As IssueGridHandler::publishIssue(), without the reader notification.
        Repo::issue()->createDoi($issue);
        $issue = Repo::issue()->get($issue->getId());
        $issue->setPublished(1);
        if (!$issue->getData('datePublished')) {
            $issue->setDatePublished(Core::getCurrentDate());
        }
        if ($context->getData('publishingMode') == \APP\journal\Journal::PUBLISHING_MODE_SUBSCRIPTION && ($delay = (int) $context->getData('delayedOpenAccessDuration'))) {
            $issue->setAccessStatus(Issue::ISSUE_ACCESS_SUBSCRIPTION);
            $issue->setOpenAccessDate(date('Y-m-d H:i:s', strtotime("+{$delay} months", strtotime(date('Y-m-d')))));
        }
        Hook::call('IssueGridHandler::publishIssue', [&$issue]);
        Repo::issue()->updateCurrent($context->getId(), $issue);
        Repo::doi()->issueUpdated($issue);
        foreach ($scheduled as $submission) {
            foreach ($submission->getData('publications') as $publication) {
                if ((int) $publication->getData('status') === Submission::STATUS_SCHEDULED && (int) $publication->getData('issueId') === $issue->getId()) {
                    if (!$publication->getData('datePublished')) {
                        $publication->setData('datePublished', $issue->getData('datePublished'));
                    }
                    Repo::publication()->publish($publication);
                    event(new MetadataChanged($submission));
                    $ctx->progress(count(array_filter($articles, fn ($a) => $a['submissionId'] <= $submission->getId())), count($articles), "Published submission {$submission->getId()}");
                }
            }
        }
        return ['applied' => true] + $plan;
    }
}
