<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/SubmissionTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionTools
 *
 * @brief Reading submissions: the lists of the editorial dashboard (the core's own views and
 *  filters), the metadata, the state of the workflow and the activity log.
 *
 *  Lists are filtered by the account's access before the count and the page are taken: section
 *  editors and assistants only ever see the submissions they are assigned to, as on the
 *  dashboard and in the REST API.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Collector;
use APP\submission\Submission;
use PKP\db\DAORegistry;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\DashboardView;
use PKP\submission\reviewRound\ReviewRoundDAO;

class SubmissionTools
{
    public const MAX_COUNT = 100;

    /** Dashboard views an editor has (reviewer views left out). */
    public const VIEWS = [
        DashboardView::TYPE_ASSIGNED, DashboardView::TYPE_ACTIVE, DashboardView::TYPE_NEEDS_EDITOR,
        DashboardView::TYPE_SUBMISSION, DashboardView::TYPE_NEEDS_REVIEWS, DashboardView::TYPE_AWAITING_REVIEWS,
        DashboardView::TYPE_REVIEWS_SUBMITTED, DashboardView::TYPE_REVIEWS_OVERDUE, DashboardView::TYPE_REVISIONS_REQUESTED,
        DashboardView::TYPE_REVISIONS_SUBMITTED, DashboardView::TYPE_INCOMPLETE_SUBMISSIONS, DashboardView::TYPE_REVIEW_EXTERNAL,
        DashboardView::TYPE_COPYEDITING, DashboardView::TYPE_PRODUCTION, DashboardView::TYPE_SCHEDULED,
        DashboardView::TYPE_PUBLISHED, DashboardView::TYPE_DECLINED,
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        return [
            new ToolDefinition(
                'list_submissions',
                'List submissions',
                'Submissions of a journal visible to the account, paginated. "view" gives exactly the lists of the editorial dashboard (e.g. needs-editor, reviews-overdue, revisions-submitted); the other filters narrow it. Returns itemsMax (total after filters) and items.',
                'submissions',
                ['properties' => [
                    'view' => ['type' => 'string', 'enum' => self::VIEWS, 'description' => 'A list of the editorial dashboard.'],
                    'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Formatter::STATUSES)], 'description' => 'Submission status.'],
                    'stage' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Formatter::STAGES)], 'description' => 'Workflow stage.'],
                    'sectionIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'issueIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'assignedToMe' => ['type' => 'boolean', 'description' => 'Only submissions the account is assigned to.'],
                    'search' => ['type' => 'string', 'description' => 'Words in title, authors, keywords or the submission ID.'],
                    'daysInactive' => ['type' => 'integer', 'description' => 'No activity for at least this many days.'],
                    'overdue' => ['type' => 'boolean', 'description' => 'With overdue reviews.'],
                    'orderBy' => ['type' => 'string', 'enum' => ['dateSubmitted', 'lastActivity', 'lastModified', 'title', 'datePublished', 'id'], 'description' => 'Default dateSubmitted.'],
                    'orderDirection' => ['type' => 'string', 'enum' => ['ASC', 'DESC'], 'description' => 'Default DESC.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT, 'description' => 'Default 20, at most 100.'],
                ]],
                ToolRegistry::EDITORS,
                self::listSubmissions(...),
            ),
            new ToolDefinition(
                'get_submission',
                'Submission metadata',
                'Editorial metadata of a submission: current version (title, abstract, keywords, authors, section, issue, license, DOI, galleys) and the list of its versions.',
                'submissions',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => ['type' => 'integer', 'description' => 'A specific version; default the current one.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::getSubmission(...),
            ),
            new ToolDefinition(
                'get_submission_workflow',
                'Workflow state',
                'Where a submission is in the workflow: stage, status, review rounds, decisions taken, participants of each stage, the stages the account works on, and the decisions the account may record now.',
                'submissions',
                ['properties' => ['submissionId' => $submissionId], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::getWorkflow(...),
            ),
            new ToolDefinition(
                'check_submission_requirements',
                'Check submission requirements',
                'Run the checks OJS makes when a submission is submitted (required metadata, languages, files, contributors), including those added by plugins such as requiredAuthorMetadata and requiredMultilingualMetadata, and list what is missing. Editors may be exempt from some plugin rules.',
                'submissions',
                ['properties' => ['submissionId' => $submissionId], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::checkRequirements(...),
            ),
            new ToolDefinition(
                'get_submission_history',
                'Activity log',
                'The activity log of a submission (assignments, decisions, files, emails sent), newest first.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT],
                ], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::getHistory(...),
            ),
        ];
    }

    public static function listSubmissions(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $session = $ctx->session;
        $userId = $session->user->getId();

        $view = $ctx->arg('view');
        if ($view !== null) {
            if (!in_array($view, self::VIEWS, true)) {
                throw ToolError::invalid('invalid_argument', '"view" must be one of: ' . implode(', ', self::VIEWS) . '.');
            }
            $views = Repo::submission()->getDashboardViews($context, $session->user, $session->rolesIn($context->getId()));
            $dashboardView = $views->get($view);
            if (!$dashboardView) {
                throw ToolError::denied('view_not_available', "The dashboard list \"{$view}\" is not available to the account in this journal.");
            }
            /** @var Collector $collector */
            $collector = $dashboardView->getCollector();
        } else {
            $collector = Repo::submission()->getCollector()->filterByContextIds([$context->getId()]);
        }

        // Access first, so that the count and the page only ever hold visible submissions.
        if (!$session->canAccessUnassigned($context->getId()) || $ctx->boolArg('assignedToMe')) {
            $collector->assignedTo([$userId]);
        }

        $statuses = [];
        foreach ((array) $ctx->arg('status', []) as $status) {
            $id = array_search($status, Formatter::STATUSES, true);
            if ($id === false) {
                throw ToolError::invalid('invalid_argument', 'Unknown status: ' . mb_substr((string) $status, 0, 32));
            }
            $statuses[] = $id;
        }
        if ($statuses) {
            $collector->filterByStatus($statuses);
        }
        $stages = [];
        foreach ((array) $ctx->arg('stage', []) as $stage) {
            $id = Formatter::stageId($stage);
            if ($id === null) {
                throw ToolError::invalid('invalid_argument', 'Unknown stage: ' . mb_substr((string) $stage, 0, 32));
            }
            $stages[] = $id;
        }
        if ($stages) {
            $collector->filterByStageIds($stages);
        }
        if ($sectionIds = $ctx->intList('sectionIds')) {
            $collector->filterBySectionIds($sectionIds);
        }
        if ($issueIds = $ctx->intList('issueIds')) {
            $collector->filterByIssueIds($issueIds);
        }
        if (($search = trim((string) $ctx->arg('search', ''))) !== '') {
            $collector->searchPhrase(mb_substr($search, 0, 200));
        }
        if ($days = $ctx->intArg('daysInactive')) {
            $collector->filterByDaysInactive(max(1, $days));
        }
        if ($ctx->boolArg('overdue')) {
            $collector->filterByOverdue(true);
        }

        $orderBy = match ((string) $ctx->arg('orderBy', 'dateSubmitted')) {
            'lastActivity' => Collector::ORDERBY_LAST_ACTIVITY,
            'lastModified' => Collector::ORDERBY_LAST_MODIFIED,
            'title' => Collector::ORDERBY_TITLE,
            'datePublished' => Collector::ORDERBY_DATE_PUBLISHED,
            'id' => Collector::ORDERBY_ID,
            default => Collector::ORDERBY_DATE_SUBMITTED,
        };
        $collector->orderBy($orderBy, strtoupper((string) $ctx->arg('orderDirection', 'DESC')) === 'ASC' ? Collector::ORDER_DIR_ASC : Collector::ORDER_DIR_DESC);

        $count = min(self::MAX_COUNT, max(1, $ctx->intArg('count', 20)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $total = $collector->limit(null)->offset(null)->getCount();
        $submissions = $collector->limit($count)->offset($offset)->getMany();

        $sectionTitles = Formatter::sectionTitles($context);
        $items = [];
        foreach ($submissions as $submission) {
            $items[] = Formatter::submissionSummary($submission, $context, $sectionTitles);
        }
        return [
            'journal' => $context->getPath(),
            'itemsMax' => $total,
            'offset' => $offset,
            'count' => count($items),
            'items' => $items,
        ];
    }

    public static function getSubmission(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publicationId = $ctx->intArg('publicationId');
        $publication = $submission->getCurrentPublication();
        $versions = [];
        foreach ($submission->getData('publications') ?? [] as $version) {
            if ($publicationId && $version->getId() === $publicationId) {
                $publication = $version;
            }
            $versions[] = [
                'publicationId' => $version->getId(),
                'version' => $version->getData('version'),
                'status' => Formatter::statusName((int) $version->getData('status')),
                'datePublished' => $version->getData('datePublished'),
                'current' => $version->getId() === (int) $submission->getData('currentPublicationId'),
            ];
        }
        if ($publicationId && $publication->getId() !== $publicationId) {
            throw ToolError::notFound('Publication');
        }

        return [
            'submissionId' => $submission->getId(),
            'journal' => $context->getPath(),
            'stage' => Formatter::stageName((int) $submission->getData('stageId')),
            'status' => Formatter::statusName((int) $submission->getData('status')),
            'locale' => $submission->getData('locale'),
            'dateSubmitted' => $submission->getData('dateSubmitted'),
            'dateLastActivity' => $submission->getData('dateLastActivity'),
            'commentsForTheEditor' => $submission->getData('commentsForTheEditors') ?: null,
            'workflowUrl' => Formatter::workflowUrl($context, $submission),
            'publication' => Formatter::publication($publication, Formatter::sectionTitles($context)),
            'versions' => $versions,
        ];
    }

    public static function getWorkflow(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $rounds = [];
        foreach ($reviewRoundDao->getBySubmissionId($submission->getId())->toArray() as $round) {
            $rounds[] = [
                'reviewRoundId' => $round->getId(),
                'stage' => Formatter::stageName((int) $round->getStageId()),
                'round' => (int) $round->getRound(),
                'statusId' => (int) $round->getStatus(),
                'status' => __($round->getStatusKey()),
            ];
        }

        $decisions = [];
        foreach (Repo::decision()->getCollector()->filterBySubmissionIds([$submission->getId()])->getMany() as $decision) {
            $type = $decision->getDecisionType();
            $editor = Repo::user()->get((int) $decision->getData('editorId'), true);
            $decisions[] = [
                'decisionId' => $decision->getId(),
                'decision' => WorkflowTools::decisionName((int) $decision->getData('decision')),
                'label' => $type?->getLabel(),
                'stage' => Formatter::stageName((int) $decision->getData('stageId')),
                'round' => $decision->getData('round'),
                'reviewRoundId' => $decision->getData('reviewRoundId'),
                'editor' => $editor?->getFullName(),
                'dateDecided' => $decision->getData('dateDecided'),
            ];
        }

        $participants = [];
        foreach (StageAssignment::with(['userGroup.userGroupStages'])->withSubmissionIds([$submission->getId()])->get() as $assignment) {
            $user = Repo::user()->get((int) $assignment->userId, true);
            $group = $assignment->userGroup;
            $participants[] = [
                'stageAssignmentId' => $assignment->id,
                'userId' => (int) $assignment->userId,
                'fullName' => $user?->getFullName(),
                'email' => $user?->getEmail(),
                'userGroupId' => (int) $assignment->userGroupId,
                'userGroup' => $group?->getLocalizedData('name'),
                'role' => $group ? Roles::name((int) $group->roleId) : null,
                'stages' => $group ? array_values(array_map(fn ($s) => Formatter::stageName((int) $s->stageId), $group->userGroupStages->all())) : [],
                'recommendOnly' => (bool) $assignment->recommendOnly,
                'canChangeMetadata' => (bool) $assignment->canChangeMetadata,
            ];
        }

        $accessible = [];
        foreach ($ctx->session->accessibleStages($context, $submission) as $stageId => $roleIds) {
            $accessible[Formatter::stageName((int) $stageId)] = Roles::names($roleIds);
        }

        $currentRound = in_array((int) $submission->getData('stageId'), [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW], true)
            ? $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), (int) $submission->getData('stageId'))
            : null;

        return [
            'submissionId' => $submission->getId(),
            'stageId' => (int) $submission->getData('stageId'),
            'stage' => Formatter::stageName((int) $submission->getData('stageId')),
            'status' => Formatter::statusName((int) $submission->getData('status')),
            'currentReviewRoundId' => $currentRound?->getId(),
            'dateSubmitted' => $submission->getData('dateSubmitted'),
            'dateLastActivity' => $submission->getData('dateLastActivity'),
            'accountStages' => $accessible,
            'availableDecisions' => WorkflowTools::availableDecisions($ctx, $submission),
            'reviewRounds' => $rounds,
            'decisions' => $decisions,
            'participants' => $participants,
            'workflowUrl' => Formatter::workflowUrl($context, $submission),
        ];
    }

    public static function checkRequirements(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        // validateSubmit() refuses a submission that was already submitted before checking it:
        // check a copy that looks unsubmitted (nothing is saved).
        $copy = clone $submission;
        $copy->setData('submissionProgress', 'review');
        $errors = Repo::submission()->validateSubmit($copy, $ctx->context());
        $messages = [];
        array_walk_recursive($errors, function ($message, $key) use (&$messages) {
            $messages[] = is_string($message) ? strip_tags($message) : json_encode($message);
        });
        return ['submissionId' => $submission->getId(), 'complete' => !$errors, 'problems' => $errors, 'messages' => array_values(array_unique($messages))];
    }

    public static function getHistory(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $count = min(self::MAX_COUNT, max(1, $ctx->intArg('count', 50)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $collector = Repo::eventLog()->getCollector()->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION, [$submission->getId()]);
        $total = $collector->getCount();
        $users = [];
        $items = [];
        foreach ($collector->limit($count)->offset($offset)->getMany() as $entry) {
            $userId = $entry->getUserId();
            if ($userId && !array_key_exists($userId, $users)) {
                $users[$userId] = Repo::user()->get($userId, true)?->getFullName();
            }
            $items[] = [
                'date' => $entry->getDateLogged(),
                'user' => $userId ? $users[$userId] : null,
                'eventType' => $entry->getEventType(),
                'message' => strip_tags((string) $entry->getTranslatedMessage()),
            ];
        }
        return ['submissionId' => $submission->getId(), 'itemsMax' => $total, 'items' => $items];
    }
}
