<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/ReviewTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewTools
 *
 * @brief Peer review from the editor's side: rounds and assignments, the reviews themselves,
 *  finding reviewers (with the statistics of the reviewer selector), and the reviewer actions of
 *  the review grid (assign, change dates, remind, cancel, reinstate, confirm and thank). The
 *  actions run the core's own forms, so emails, notifications and the activity log are the
 *  ones OJS produces.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Submission;
use PKP\controllers\grid\users\reviewer\form\AdvancedSearchReviewerForm;
use PKP\controllers\grid\users\reviewer\form\EditReviewForm;
use PKP\controllers\grid\users\reviewer\form\ReinstateReviewerForm;
use PKP\controllers\grid\users\reviewer\form\ReviewReminderForm;
use PKP\controllers\grid\users\reviewer\form\ThankReviewerForm;
use PKP\controllers\grid\users\reviewer\form\UnassignReviewerForm;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\facades\Locale;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\log\SubmissionEmailLogEventType;
use PKP\mail\Mailable;
use PKP\mail\mailables\ReviewerReinstate;
use PKP\mail\mailables\ReviewerUnassign;
use PKP\notification\Notification;
use PKP\security\Role;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submission\reviewRound\ReviewRoundDAO;
use PKP\submissionFile\SubmissionFile;
use Illuminate\Support\Facades\Mail;

class ReviewTools
{
    public const METHODS = [
        ReviewAssignment::SUBMISSION_REVIEW_METHOD_ANONYMOUS => 'anonymous',
        ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS => 'double_anonymous',
        ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN => 'open',
    ];

    public const RECOMMENDATIONS = [
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_ACCEPT => 'accept',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_PENDING_REVISIONS => 'revisions_required',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_RESUBMIT_HERE => 'resubmit_for_review',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_RESUBMIT_ELSEWHERE => 'resubmit_elsewhere',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_DECLINE => 'decline',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_SEE_COMMENTS => 'see_comments',
    ];

    public static function methodName(int $method): string
    {
        return self::METHODS[$method] ?? (string) $method;
    }

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        $assignmentId = ['type' => 'integer', 'description' => 'Review assignment ID (list_reviews).'];
        $date = ['type' => 'string', 'description' => 'Date YYYY-MM-DD.', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'];
        $message = ['type' => 'string', 'description' => 'Email body (HTML). Default: the journal template filled for this reviewer (see the preview).'];
        return [
            new ToolDefinition(
                'list_reviews',
                'List reviews',
                'Review rounds of a submission and, in each, the reviewers with status, method, dates (assigned, response due, review due, completed), recommendation and whether the editor has confirmed the review.',
                'review',
                ['properties' => ['submissionId' => $submissionId, 'reviewRoundId' => ['type' => 'integer', 'description' => 'Only this round.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::listReviews(...),
            ),
            new ToolDefinition(
                'get_review',
                'Read review',
                'A review: recommendation, comments for author and editor, review form answers, competing interests and attached files.',
                'review',
                ['properties' => ['submissionId' => $submissionId, 'reviewAssignmentId' => $assignmentId], 'required' => ['submissionId', 'reviewAssignmentId']],
                ToolRegistry::EDITORS,
                self::getReview(...),
            ),
            new ToolDefinition(
                'search_reviewers',
                'Search reviewers',
                'Reviewers of the journal with their workload and history (active and completed reviews, declined, average days, last assignment, rating) and review interests. Excludes people already reviewing the submission when submissionId is given.',
                'review',
                ['properties' => [
                    'search' => ['type' => 'string', 'description' => 'Name, email, affiliation or interest.'],
                    'submissionId' => ['type' => 'integer', 'description' => 'Leave out reviewers already assigned to the current round of this submission.'],
                    'maxActiveReviews' => ['type' => 'integer', 'minimum' => 0],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ]],
                ToolRegistry::DECIDERS,
                self::searchReviewers(...),
            ),
            new ToolDefinition(
                'assign_reviewer',
                'Assign reviewer',
                'Invite a reviewer to the current review round, with due dates, review method, the review files they may see and the request email (journal template unless replaced).',
                'review',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'reviewerId' => ['type' => 'integer', 'description' => 'User ID of someone with the reviewer role (search_reviewers).'],
                    'reviewRoundId' => ['type' => 'integer', 'description' => 'Default the current round.'],
                    'responseDueDate' => $date,
                    'reviewDueDate' => $date,
                    'reviewMethod' => ['type' => 'string', 'enum' => array_values(self::METHODS)],
                    'reviewFormId' => ['type' => 'integer'],
                    'fileIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Review files the reviewer can see; default all files of the round.'],
                    'sendEmail' => ['type' => 'boolean', 'description' => 'Default true.'],
                    'emailTemplate' => ['type' => 'string', 'description' => 'Template key; default REVIEW_REQUEST (or REVIEW_REQUEST_SUBSEQUENT).'],
                    'message' => $message,
                ], 'required' => ['submissionId', 'reviewerId']],
                ToolRegistry::DECIDERS,
                self::assignReviewer(...),
                write: true,
            ),
            new ToolDefinition(
                'update_review_assignment',
                'Change review dates',
                'Change the due dates, review method, review form or visible files of a review assignment (the reviewer is notified when dates or method change).',
                'review',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'reviewAssignmentId' => $assignmentId,
                    'responseDueDate' => $date,
                    'reviewDueDate' => $date,
                    'reviewMethod' => ['type' => 'string', 'enum' => array_values(self::METHODS)],
                    'reviewFormId' => ['type' => 'integer'],
                    'fileIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ], 'required' => ['submissionId', 'reviewAssignmentId']],
                ToolRegistry::DECIDERS,
                self::updateReviewAssignment(...),
                write: true,
            ),
            new ToolDefinition(
                'remind_reviewer',
                'Remind reviewer',
                'Send the reviewer a reminder (REVIEW_REMIND template unless replaced).',
                'review',
                ['properties' => ['submissionId' => $submissionId, 'reviewAssignmentId' => $assignmentId, 'message' => $message], 'required' => ['submissionId', 'reviewAssignmentId']],
                ToolRegistry::DECIDERS,
                self::remindReviewer(...),
                write: true,
            ),
            new ToolDefinition(
                'unassign_reviewer',
                'Cancel or remove reviewer',
                'Cancel a review the reviewer accepted, or remove an invitation not yet answered. Notifies the reviewer unless sendEmail=false.',
                'review',
                ['properties' => ['submissionId' => $submissionId, 'reviewAssignmentId' => $assignmentId, 'sendEmail' => ['type' => 'boolean'], 'message' => $message], 'required' => ['submissionId', 'reviewAssignmentId']],
                ToolRegistry::DECIDERS,
                self::unassignReviewer(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'reinstate_reviewer',
                'Reinstate reviewer',
                'Reinstate a cancelled review. Notifies the reviewer unless sendEmail=false.',
                'review',
                ['properties' => ['submissionId' => $submissionId, 'reviewAssignmentId' => $assignmentId, 'sendEmail' => ['type' => 'boolean'], 'message' => $message], 'required' => ['submissionId', 'reviewAssignmentId']],
                ToolRegistry::DECIDERS,
                self::reinstateReviewer(...),
                write: true,
            ),
            new ToolDefinition(
                'confirm_review',
                'Confirm review',
                'Mark a review as read and considered by the editor (as the "Confirm" button does), optionally rating the reviewer (1-5), and optionally thank the reviewer by email.',
                'review',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'reviewAssignmentId' => $assignmentId,
                    'rating' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                    'thankReviewer' => ['type' => 'boolean', 'description' => 'Send the REVIEW_ACK email.'],
                    'message' => $message,
                ], 'required' => ['submissionId', 'reviewAssignmentId']],
                ToolRegistry::DECIDERS,
                self::confirmReview(...),
                write: true,
            ),
        ];
    }

    /** A review round of the submission: the given one (checked) or the current one of the stage. */
    public static function reviewRound(Submission $submission, ?int $reviewRoundId, ?int $stageId = null): ReviewRound
    {
        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        if ($reviewRoundId) {
            $round = $reviewRoundDao->getById($reviewRoundId);
            if (!$round || (int) $round->getSubmissionId() !== $submission->getId()) {
                throw ToolError::notFound('Review round');
            }
            return $round;
        }
        $stageId ??= in_array((int) $submission->getData('stageId'), [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW], true)
            ? (int) $submission->getData('stageId')
            : WORKFLOW_STAGE_ID_EXTERNAL_REVIEW;
        $round = $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), $stageId);
        if (!$round) {
            throw ToolError::invalid('no_review_round', 'The submission has no review round; send it to review first (record_decision send_to_review).');
        }
        return $round;
    }

    /** A review assignment of the submission, with the account working on its review stage. */
    protected static function assignment(ToolContext $ctx, Submission $submission, array $roles = ToolRegistry::EDITORS): array
    {
        $assignment = Repo::reviewAssignment()->get($ctx->requireInt('reviewAssignmentId'));
        if (!$assignment || (int) $assignment->getSubmissionId() !== $submission->getId()) {
            throw ToolError::notFound('Review assignment');
        }
        $ctx->session->requireStageRole($ctx->context(), $submission, (int) $assignment->getStageId(), $roles, 'Working on reviews');
        $round = self::reviewRound($submission, (int) $assignment->getReviewRoundId());
        return [$assignment, $round];
    }

    protected static function assignmentSummary(ReviewAssignment $assignment): array
    {
        $reviewer = Repo::user()->get((int) $assignment->getReviewerId(), true);
        return array_filter([
            'reviewAssignmentId' => $assignment->getId(),
            'reviewRoundId' => (int) $assignment->getReviewRoundId(),
            'round' => (int) $assignment->getRound(),
            'reviewer' => Formatter::user($reviewer),
            'statusId' => (int) $assignment->getStatus(),
            'status' => __($assignment->getStatusKey()),
            'method' => self::methodName((int) $assignment->getReviewMethod()),
            'dateAssigned' => $assignment->getDateAssigned(),
            'dateConfirmed' => $assignment->getDateConfirmed(),
            'dateResponseDue' => $assignment->getDateResponseDue(),
            'dateDue' => $assignment->getDateDue(),
            'dateCompleted' => $assignment->getDateCompleted(),
            'dateReminded' => $assignment->getDateReminded(),
            'declined' => (bool) $assignment->getDeclined(),
            'cancelled' => (bool) $assignment->getCancelled(),
            'recommendation' => $assignment->getRecommendation() ? (self::RECOMMENDATIONS[(int) $assignment->getRecommendation()] ?? (string) $assignment->getRecommendation()) : null,
            'considered' => in_array((int) $assignment->getConsidered(), [ReviewAssignment::REVIEW_ASSIGNMENT_CONSIDERED, ReviewAssignment::REVIEW_ASSIGNMENT_RECONSIDERED], true),
            'rating' => $assignment->getQuality() ? (int) $assignment->getQuality() : null,
            'reviewFormId' => $assignment->getReviewFormId() ?: null,
        ], fn ($v) => $v !== null);
    }

    public static function listReviews(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $onlyRound = $ctx->intArg('reviewRoundId');
        $stages = $ctx->session->accessibleStages($ctx->context(), $submission);
        $rounds = [];
        foreach ($reviewRoundDao->getBySubmissionId($submission->getId())->toArray() as $round) {
            if (($onlyRound && $round->getId() !== $onlyRound) || empty($stages[(int) $round->getStageId()])) {
                continue;
            }
            $assignments = Repo::reviewAssignment()->getCollector()->filterByReviewRoundIds([$round->getId()])->getMany();
            $rounds[] = [
                'reviewRoundId' => $round->getId(),
                'stage' => Formatter::stageName((int) $round->getStageId()),
                'round' => (int) $round->getRound(),
                'status' => __($round->getStatusKey()),
                'assignments' => array_values(array_map(self::assignmentSummary(...), $assignments->all())),
            ];
        }
        return ['submissionId' => $submission->getId(), 'rounds' => $rounds];
    }

    public static function getReview(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        [$assignment] = self::assignment($ctx, $submission);
        $data = self::assignmentSummary($assignment);

        $commentDao = DAORegistry::getDAO('SubmissionCommentDAO'); /** @var \PKP\submission\SubmissionCommentDAO $commentDao */
        $comments = $commentDao->getReviewerCommentsByReviewerId($submission->getId(), null, $assignment->getId());
        $data['comments'] = [];
        while ($comment = $comments->next()) {
            $data['comments'][] = [
                'forAuthorAndEditor' => (bool) $comment->getViewable(),
                'title' => $comment->getCommentTitle() ?: null,
                'comment' => $comment->getComments(),
                'date' => $comment->getDatePosted(),
            ];
        }
        $data['competingInterests'] = $assignment->getCompetingInterests() ?: null;

        if ($assignment->getReviewFormId()) {
            $reviewFormDao = DAORegistry::getDAO('ReviewFormDAO'); /** @var \PKP\reviewForm\ReviewFormDAO $reviewFormDao */
            $elementDao = DAORegistry::getDAO('ReviewFormElementDAO'); /** @var \PKP\reviewForm\ReviewFormElementDAO $elementDao */
            $responseDao = DAORegistry::getDAO('ReviewFormResponseDAO'); /** @var \PKP\reviewForm\ReviewFormResponseDAO $responseDao */
            $form = $reviewFormDao->getById($assignment->getReviewFormId());
            $answers = [];
            foreach ($elementDao->getByReviewFormId($assignment->getReviewFormId())->toArray() as $element) {
                $response = $responseDao->getReviewFormResponse($assignment->getId(), $element->getId());
                $value = $response?->getValue();
                $options = $element->getLocalizedPossibleResponses();
                if (is_array($options) && $value !== null) {
                    $value = is_array($value)
                        ? array_values(array_map(fn ($v) => $options[$v] ?? $v, $value))
                        : ($options[$value] ?? $value);
                }
                $answers[] = ['question' => strip_tags((string) $element->getLocalizedQuestion()), 'forAuthor' => (bool) $element->getIncluded(), 'answer' => $value];
            }
            $data['reviewForm'] = ['title' => $form?->getLocalizedTitle(), 'answers' => $answers];
        }

        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, [$assignment->getId()])
            ->getMany();
        $data['files'] = array_values(array_map(fn (SubmissionFile $f) => FileTools::fileSummary($f), $files->all()));
        return $data;
    }

    public static function searchReviewers(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $count = min(100, max(1, $ctx->intArg('count', 20)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $collector = Repo::user()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByRoleIds([Role::ROLE_ID_REVIEWER])
            ->includeReviewerData(true);
        if (($search = trim((string) $ctx->arg('search', ''))) !== '') {
            $collector->searchPhrase(mb_substr($search, 0, 100));
        }
        $max = $ctx->intArg('maxActiveReviews');
        if ($max !== null) {
            $collector->filterByReviewsActive(0, max(0, $max));
        }
        if ($submissionId = $ctx->intArg('submissionId')) {
            $ctx->submissionId = $submissionId;
            $submission = $ctx->session->requireSubmission($context, $submissionId);
            try {
                $round = self::reviewRound($submission, null);
                $assigned = Repo::reviewAssignment()->getCollector()->filterByReviewRoundIds([$round->getId()])->getMany()
                    ->map(fn ($a) => (int) $a->getReviewerId())->values()->all();
                if ($assigned) {
                    $collector->excludeUserIds($assigned);
                }
            } catch (ToolError) {
                // No round yet: nobody to leave out.
            }
        }
        $total = $collector->getCount();
        $items = [];
        foreach ($collector->limit($count)->offset($offset)->getMany() as $user) {
            $items[] = array_filter(Formatter::user($user) + [
                'interests' => Repo::userInterest()->getInterestsString($user) ?: null,
                'activeReviews' => (int) $user->getData('incompleteCount'),
                'completedReviews' => (int) $user->getData('completeCount'),
                'declinedReviews' => (int) $user->getData('declinedCount'),
                'cancelledReviews' => (int) $user->getData('cancelledCount'),
                'averageDays' => $user->getData('averageTime') ?: null,
                'lastAssigned' => $user->getData('lastAssigned'),
                'rating' => $user->getData('reviewerRating'),
            ], fn ($v) => $v !== null);
        }
        return ['itemsMax' => $total, 'items' => $items];
    }

    protected static function methodId(?string $name, int $default): int
    {
        if ($name === null || $name === '') {
            return $default;
        }
        $id = array_search($name, self::METHODS, true);
        if ($id === false) {
            throw ToolError::invalid('invalid_argument', '"reviewMethod" must be one of: ' . implode(', ', self::METHODS) . '.');
        }
        return (int) $id;
    }

    protected static function date(ToolContext $ctx, string $name, ?string $default): ?string
    {
        $value = $ctx->arg($name);
        if ($value === null || $value === '') {
            return $default ? substr($default, 0, 10) : null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) || !strtotime((string) $value)) {
            throw ToolError::invalid('invalid_argument', "\"{$name}\" must be a date YYYY-MM-DD.");
        }
        return (string) $value;
    }

    /** @return SubmissionFile[] by id */
    protected static function roundFiles(Submission $submission, ReviewRound $round): array
    {
        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByReviewRoundIds([$round->getId()])
            ->filterByFileStages([$round->getStageId() == WORKFLOW_STAGE_ID_INTERNAL_REVIEW ? SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE : SubmissionFile::SUBMISSION_FILE_REVIEW_FILE])
            ->getMany();
        $byId = [];
        foreach ($files as $file) {
            $byId[$file->getId()] = $file;
        }
        return $byId;
    }

    protected static function selectedFiles(ToolContext $ctx, array $available, ?array $default = null): array
    {
        if (!is_array($ctx->arg('fileIds'))) {
            return $default ?? array_keys($available);
        }
        $ids = $ctx->intList('fileIds');
        if ($unknown = array_diff($ids, array_keys($available))) {
            throw ToolError::invalid('invalid_file', 'These files are not review files of the round: ' . implode(', ', $unknown) . '.');
        }
        return $ids;
    }

    public static function assignReviewer(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $round = self::reviewRound($submission, $ctx->intArg('reviewRoundId'));
        $ctx->session->requireStageRole($context, $submission, (int) $round->getStageId(), ToolRegistry::DECIDERS, 'Assigning reviewers');
        if ((int) $submission->getData('stageId') !== (int) $round->getStageId()) {
            throw ToolError::invalid('not_in_review', 'The submission is not in this review stage now.');
        }

        $reviewerId = $ctx->requireInt('reviewerId');
        $reviewer = Repo::user()->get($reviewerId);
        /** @var \PKP\security\RoleDAO $roleDao */
        $roleDao = DAORegistry::getDAO('RoleDAO');
        if (!$reviewer || !$roleDao->userHasRole($context->getId(), $reviewerId, Role::ROLE_ID_REVIEWER)) {
            throw ToolError::invalid('not_a_reviewer', 'This user has no reviewer role in the journal.');
        }
        if (Repo::reviewAssignment()->getCollector()->filterByReviewRoundIds([$round->getId()])->filterByReviewerIds([$reviewerId])->getCount()) {
            throw ToolError::invalid('already_assigned', 'This reviewer is already assigned to the round.');
        }

        $form = new AdvancedSearchReviewerForm($submission, $round);
        $form->initData();
        $available = self::roundFiles($submission, $round);
        $selected = self::selectedFiles($ctx, $available);
        $sendEmail = $ctx->boolArg('sendEmail', true);
        $templateKey = (string) ($ctx->arg('emailTemplate') ?: ($round->getRound() > 1 ? 'REVIEW_REQUEST_SUBSEQUENT' : 'REVIEW_REQUEST'));
        $template = Repo::emailTemplate()->getByKey($context->getId(), $templateKey);
        if ($sendEmail && !$template) {
            throw ToolError::invalid('invalid_template', "Email template {$templateKey} not found.");
        }

        $data = [
            'reviewerId' => $reviewerId,
            'responseDueDate' => self::date($ctx, 'responseDueDate', $form->getData('responseDueDate')),
            'reviewDueDate' => self::date($ctx, 'reviewDueDate', $form->getData('reviewDueDate')),
            'reviewMethod' => self::methodId($ctx->arg('reviewMethod'), (int) $form->getData('reviewMethod')),
            'reviewFormId' => $ctx->intArg('reviewFormId', (int) $form->getData('reviewFormId')),
            'selectedFiles' => $selected,
            'skipEmail' => !$sendEmail,
            'template' => $templateKey,
            'personalMessage' => (string) ($ctx->arg('message') ?? ($template ? $template->getLocalizedData('body') : '')),
        ];
        if (strtotime($data['reviewDueDate']) < strtotime($data['responseDueDate'])) {
            throw ToolError::invalid('invalid_dates', 'The review due date cannot be before the response due date.');
        }

        $plan = [
            'reviewer' => Formatter::user($reviewer),
            'reviewRoundId' => $round->getId(),
            'round' => (int) $round->getRound(),
            'responseDueDate' => $data['responseDueDate'],
            'reviewDueDate' => $data['reviewDueDate'],
            'reviewMethod' => self::methodName($data['reviewMethod']),
            'files' => array_values(array_map(fn ($id) => FileTools::fileSummary($available[$id]), $selected)),
            'email' => $sendEmail ? ['template' => $templateKey, 'subject' => $template->getLocalizedData('subject'), 'body' => $data['personalMessage']] : 'not sent',
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Invite {$reviewer->getFullName()} to review submission {$submission->getId()} (round {$round->getRound()}).", $plan);
        }

        foreach ($data as $key => $value) {
            $form->setData($key, $value);
        }
        // EditorAction::addReviewer() reads these from the request.
        $ctx->requestVars = ['skipEmail' => $data['skipEmail'] ? 1 : 0, 'template' => $templateKey, 'personalMessage' => $data['personalMessage']];
        $assignment = $ctx->asAgent(fn () => $form->execute());

        return ['applied' => true, 'reviewAssignmentId' => $assignment?->getId()] + $plan;
    }

    public static function updateReviewAssignment(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        [$assignment, $round] = self::assignment($ctx, $submission, ToolRegistry::DECIDERS);
        $available = self::roundFiles($submission, $round);
        $reviewFilesDao = DAORegistry::getDAO('ReviewFilesDAO'); /** @var \PKP\submission\ReviewFilesDAO $reviewFilesDao */
        $current = array_values(array_filter(array_keys($available), fn ($id) => $reviewFilesDao->check($assignment->getId(), $id)));
        $data = [
            'responseDueDate' => self::date($ctx, 'responseDueDate', $assignment->getDateResponseDue()),
            'reviewDueDate' => self::date($ctx, 'reviewDueDate', $assignment->getDateDue()),
            'reviewMethod' => self::methodId($ctx->arg('reviewMethod'), (int) $assignment->getReviewMethod()),
            'reviewFormId' => $ctx->intArg('reviewFormId', (int) $assignment->getReviewFormId()),
            'selectedFiles' => self::selectedFiles($ctx, $available, $current),
        ];
        $plan = [
            'reviewer' => $assignment->getReviewerFullName(),
            'before' => ['responseDueDate' => substr((string) $assignment->getDateResponseDue(), 0, 10), 'reviewDueDate' => substr((string) $assignment->getDateDue(), 0, 10), 'reviewMethod' => self::methodName((int) $assignment->getReviewMethod()), 'fileIds' => $current],
            'after' => ['responseDueDate' => $data['responseDueDate'], 'reviewDueDate' => $data['reviewDueDate'], 'reviewMethod' => self::methodName($data['reviewMethod']), 'fileIds' => $data['selectedFiles']],
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change review assignment {$assignment->getId()}.", $plan);
        }
        $form = new EditReviewForm($assignment, $submission);
        foreach ($data as $key => $value) {
            $form->setData($key, $value);
        }
        $form->execute();
        return ['applied' => true] + $plan;
    }

    public static function remindReviewer(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        [$assignment] = self::assignment($ctx, $submission, ToolRegistry::DECIDERS);
        if ($assignment->getDateCompleted() || $assignment->getDeclined() || $assignment->getCancelled()) {
            throw ToolError::invalid('review_closed', 'This review is completed, declined or cancelled: no reminder to send.');
        }
        $form = new ReviewReminderForm($assignment);
        $form->initData();
        $message = (string) ($ctx->arg('message') ?? $form->getData('message'));
        $plan = ['reviewer' => $assignment->getReviewerFullName(), 'reviewDueDate' => $assignment->getDateDue(), 'body' => $message];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Send a reminder to {$assignment->getReviewerFullName()}.", $plan);
        }
        $form->setData('message', $message);
        $form->execute();
        return ['applied' => true] + $plan;
    }

    /** Email of the reviewer grid's unassign and reinstate actions (PKPReviewerGridHandler::createMail). */
    protected static function sendReviewerMail(Mailable $mailable, string $templateKey, string $body, SubmissionEmailLogEventType $eventType, Submission $submission, ReviewAssignment $assignment, ToolContext $ctx): void
    {
        $template = Repo::emailTemplate()->getByKey($ctx->context()->getId(), $templateKey);
        if ($template?->getLocalizedData('subject')) {
            $mailable->subject($template->getLocalizedData('subject'));
        }
        $mailable->body($body)->sender($ctx->session->user)->recipients([Repo::user()->get($assignment->getReviewerId())]);
        Mail::send($mailable);
        Repo::emailLogEntry()->logMailable($eventType, $mailable, $submission, $ctx->session->user);
    }

    public static function unassignReviewer(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        [$assignment, $round] = self::assignment($ctx, $submission, ToolRegistry::DECIDERS);
        if ($assignment->getCancelled()) {
            throw ToolError::invalid('already_cancelled', 'This review is already cancelled.');
        }
        $form = new UnassignReviewerForm($assignment, $round, $submission);
        $form->initData();
        $sendEmail = $ctx->boolArg('sendEmail', true);
        $message = (string) ($ctx->arg('message') ?? $form->getData('personalMessage'));
        $plan = [
            'reviewer' => $assignment->getReviewerFullName(),
            'effect' => $assignment->getDateConfirmed() ? 'cancel the accepted review (kept in history)' : 'delete the invitation',
            'email' => $sendEmail ? ['body' => $message] : 'not sent',
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Unassign {$assignment->getReviewerFullName()} from submission {$submission->getId()}.", $plan);
        }
        $form->setData('personalMessage', $message);
        $form->setData('skipEmail', !$sendEmail);
        if ($form->execute() && $sendEmail) {
            self::sendReviewerMail(new ReviewerUnassign($context, $submission, $assignment), ReviewerUnassign::getEmailTemplateKey(), $message, SubmissionEmailLogEventType::REVIEW_CANCEL, $submission, $assignment, $ctx);
        }
        return ['applied' => true] + $plan;
    }

    public static function reinstateReviewer(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        [$assignment, $round] = self::assignment($ctx, $submission, ToolRegistry::DECIDERS);
        if (!$assignment->getCancelled()) {
            throw ToolError::invalid('not_cancelled', 'Only a cancelled review can be reinstated.');
        }
        $form = new ReinstateReviewerForm($assignment, $round, $submission);
        $form->initData();
        $sendEmail = $ctx->boolArg('sendEmail', true);
        $message = (string) ($ctx->arg('message') ?? $form->getData('personalMessage'));
        $plan = ['reviewer' => $assignment->getReviewerFullName(), 'email' => $sendEmail ? ['body' => $message] : 'not sent'];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Reinstate {$assignment->getReviewerFullName()} on submission {$submission->getId()}.", $plan);
        }
        $form->setData('personalMessage', $message);
        $form->setData('skipEmail', !$sendEmail);
        if ($form->execute() && $sendEmail) {
            self::sendReviewerMail(new ReviewerReinstate($context, $submission, $assignment), ReviewerReinstate::getEmailTemplateKey(), $message, SubmissionEmailLogEventType::REVIEW_REINSTATED, $submission, $assignment, $ctx);
        }
        return ['applied' => true] + $plan;
    }

    public static function confirmReview(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        [$assignment] = self::assignment($ctx, $submission, ToolRegistry::DECIDERS);
        if ($assignment->getDeclined() || $assignment->getCancelled()) {
            throw ToolError::invalid('review_closed', 'A declined or cancelled review cannot be confirmed.');
        }
        $rating = $ctx->intArg('rating');
        if ($rating !== null && ($rating < 1 || $rating > 5)) {
            throw ToolError::invalid('invalid_argument', '"rating" must be between 1 and 5.');
        }
        $thank = $ctx->boolArg('thankReviewer');
        $thankForm = null;
        $message = null;
        if ($thank) {
            $thankForm = new ThankReviewerForm($assignment);
            $thankForm->initData();
            $message = (string) ($ctx->arg('message') ?? $thankForm->getData('message'));
        }
        $plan = [
            'reviewer' => $assignment->getReviewerFullName(),
            'completesReview' => !$assignment->getDateCompleted(),
            'rating' => $rating,
            'thankEmail' => $thank ? ['body' => $message] : 'not sent',
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Confirm the review of {$assignment->getReviewerFullName()}" . (!$assignment->getDateCompleted() ? ' (it is not submitted yet: confirming completes it on the reviewer\'s behalf)' : '') . '.', $plan);
        }

        // What the "Confirm" button does (PKPReviewerGridHandler::reviewRead).
        $now = Core::getCurrentDate();
        $changes = [
            'quality' => $rating,
            'dateRated' => $rating ? $now : null,
            'considered' => in_array((int) $assignment->getConsidered(), [ReviewAssignment::REVIEW_ASSIGNMENT_NEW, ReviewAssignment::REVIEW_ASSIGNMENT_VIEWED], true)
                ? ReviewAssignment::REVIEW_ASSIGNMENT_CONSIDERED
                : ReviewAssignment::REVIEW_ASSIGNMENT_RECONSIDERED,
            'dateConsidered' => $now,
        ];
        if (!$assignment->getDateCompleted()) {
            $changes['dateConfirmed'] = $changes['dateCompleted'] = $now;
        }
        Repo::reviewAssignment()->edit($assignment, $changes);
        Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CONFIRMED,
            'userId' => $ctx->session->user->getId(),
            'message' => 'log.review.reviewConfirmed',
            'isTranslated' => false,
            'dateLogged' => $now,
            'editorName' => $ctx->session->user->getFullName(),
            'submissionId' => $submission->getId(),
            'round' => $assignment->getRound(),
        ]));
        Notification::withAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, $assignment->getId())
            ->withUserId($assignment->getReviewerId())
            ->withType(Notification::NOTIFICATION_TYPE_REVIEW_ASSIGNMENT)
            ->delete();
        if (class_exists(\APP\orcid\actions\SendReviewToOrcid::class)) {
            try {
                (new \APP\orcid\actions\SendReviewToOrcid($assignment->getId()))->execute();
            } catch (\Throwable $e) {
                error_log('ojsbrMcp: ORCID review deposit failed: ' . $e->getMessage());
            }
        }
        if ($thankForm) {
            // A form built on the assignment as it is now: the core saves its whole object.
            $thankForm = new ThankReviewerForm(Repo::reviewAssignment()->get($assignment->getId()));
            $thankForm->setData('message', $message);
            $thankForm->setData('skipEmail', false);
            $thankForm->execute();
        }
        return ['applied' => true] + $plan;
    }
}
