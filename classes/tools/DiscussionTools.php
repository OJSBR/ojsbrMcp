<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/DiscussionTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DiscussionTools
 *
 * @brief The discussions of a submission (OJS "queries"): reading, opening a new one, replying,
 *  closing and reopening. Who sees and changes what follows the core's QueriesAccessHelper:
 *  managers see every discussion of a stage, everyone else only those they take part in.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PKP\controllers\grid\queries\QueriesAccessHelper;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\note\Note;
use PKP\notification\Notification;
use PKP\notification\NotificationSubscriptionSettingsDAO;
use PKP\query\Query;
use PKP\query\QueryParticipant;
use PKP\stageAssignment\StageAssignment;

class DiscussionTools
{
    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        $discussionId = ['type' => 'integer', 'description' => 'Discussion ID (list_discussions).'];
        return [
            new ToolDefinition(
                'list_discussions',
                'List discussions',
                'Discussions visible to the account: subject, stage, participants, number of messages, open or closed, last activity, who wrote last. With submissionId, those of that submission; without it, those of the whole journal (open ones by default), most recent activity first. awaitingReply=true lists the open discussions the account takes part in whose latest message is from someone else.',
                'discussions',
                ['properties' => [
                    'submissionId' => ['type' => 'integer', 'description' => 'Submission ID. Leave it out to list across the journal.'],
                    'stage' => ['type' => 'string', 'enum' => array_values(Formatter::STAGES)],
                    'status' => ['type' => 'string', 'enum' => ['open', 'closed', 'all'], 'description' => 'Default "all" with submissionId, "open" without it.'],
                    'awaitingReply' => ['type' => 'boolean', 'description' => 'Only open discussions the account takes part in whose latest message is not the account\'s.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Without submissionId.'],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Without submissionId; default 30.'],
                ]],
                ToolRegistry::EDITORS,
                self::listDiscussions(...),
            ),
            new ToolDefinition(
                'get_discussion',
                'Read discussion',
                'All messages of a discussion, with author, date and attached files.',
                'discussions',
                ['properties' => ['submissionId' => $submissionId, 'discussionId' => $discussionId], 'required' => ['submissionId', 'discussionId']],
                ToolRegistry::EDITORS,
                self::getDiscussion(...),
            ),
            new ToolDefinition(
                'create_discussion',
                'Start discussion',
                'Start a discussion on a stage of a submission with participants of that stage (editors, authors, copyeditors...). Each participant is notified by email.',
                'discussions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'stage' => ['type' => 'string', 'enum' => array_values(Formatter::STAGES), 'description' => 'Default the current stage.'],
                    'participantIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'User IDs of participants of the submission (get_submission_workflow participants).'],
                    'subject' => ['type' => 'string'],
                    'message' => ['type' => 'string', 'description' => 'HTML.'],
                ], 'required' => ['submissionId', 'participantIds', 'subject', 'message']],
                ToolRegistry::EDITORS,
                self::createDiscussion(...),
                write: true,
            ),
            new ToolDefinition(
                'reply_discussion',
                'Reply to discussion',
                'Add a message to a discussion; the other participants are notified by email. Replying to a closed discussion reopens it.',
                'discussions',
                ['properties' => ['submissionId' => $submissionId, 'discussionId' => $discussionId, 'message' => ['type' => 'string', 'description' => 'HTML.']], 'required' => ['submissionId', 'discussionId', 'message']],
                ToolRegistry::EDITORS,
                self::replyDiscussion(...),
                write: true,
            ),
            new ToolDefinition(
                'set_discussion_status',
                'Close or reopen discussion',
                'Close or reopen a discussion.',
                'discussions',
                ['properties' => ['submissionId' => $submissionId, 'discussionId' => $discussionId, 'closed' => ['type' => 'boolean']], 'required' => ['submissionId', 'discussionId', 'closed']],
                ToolRegistry::EDITORS,
                self::setStatus(...),
                write: true,
            ),
        ];
    }

    protected static function accessHelper(ToolContext $ctx, Submission $submission): QueriesAccessHelper
    {
        return new QueriesAccessHelper([
            Application::ASSOC_TYPE_SUBMISSION => $submission,
            Application::ASSOC_TYPE_ACCESSIBLE_WORKFLOW_STAGES => $ctx->session->accessibleStages($ctx->context(), $submission),
            Application::ASSOC_TYPE_USER_ROLES => $ctx->session->rolesIn($ctx->context()->getId()),
        ], $ctx->session->user);
    }

    /** A discussion of the submission the account may see. */
    protected static function discussion(ToolContext $ctx, Submission $submission): Query
    {
        $query = Query::find($ctx->requireInt('discussionId'));
        if (!$query || (int) $query->assocType !== Application::ASSOC_TYPE_SUBMISSION || (int) $query->assocId !== $submission->getId()) {
            throw ToolError::notFound('Discussion');
        }
        if (!self::canSee($ctx, $submission, $query)) {
            throw ToolError::notFound('Discussion');
        }
        return $query;
    }

    /** As the discussion grid: the stage is the account's, and it manages the stage or takes part. */
    public static function canSee(ToolContext $ctx, Submission $submission, Query $query): bool
    {
        if ((int) $query->assocType !== Application::ASSOC_TYPE_SUBMISSION || (int) $query->assocId !== $submission->getId()) {
            return false;
        }
        $stages = $ctx->session->accessibleStages($ctx->context(), $submission);
        if (empty($stages[(int) $query->stageId])) {
            return false;
        }
        return self::accessHelper($ctx, $submission)->getCanListAll((int) $query->stageId)
            || QueryParticipant::withQueryId($query->id)->withUserId($ctx->session->user->getId())->exists();
    }

    public static function listDiscussions(ToolContext $ctx, array $args): array
    {
        $onlyStage = $ctx->arg('stage') !== null ? Formatter::stageId($ctx->arg('stage')) : null;
        if ($ctx->arg('stage') !== null && !$onlyStage) {
            throw ToolError::invalid('invalid_argument', 'Unknown stage.');
        }
        $awaitingReply = $ctx->boolArg('awaitingReply');
        $status = $awaitingReply ? 'open' : $ctx->arg('status', $ctx->intArg('submissionId') !== null ? 'all' : 'open');
        if (!in_array($status, ['open', 'closed', 'all'], true)) {
            throw ToolError::invalid('invalid_argument', '"status" must be open, closed or all.');
        }
        $userId = $ctx->session->user->getId();
        $context = $ctx->context();

        $queries = Query::query()
            ->select('queries.*')
            ->selectSub(DB::table('notes')->selectRaw('MAX(date_created)')->where('assoc_type', Application::ASSOC_TYPE_QUERY)->whereColumn('assoc_id', 'queries.query_id'), 'last_activity')
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION);
        if ($onlyStage) {
            $queries->where('stage_id', $onlyStage);
        }
        if ($status !== 'all') {
            $queries->where('closed', $status === 'closed');
        }
        if ($awaitingReply) {
            // The account takes part and someone else wrote the latest message.
            $queries->withUserId($userId)->whereRaw(
                '(SELECT n.user_id FROM notes n WHERE n.assoc_type = ? AND n.assoc_id = queries.query_id ORDER BY n.date_created DESC, n.note_id DESC LIMIT 1) <> ?',
                [Application::ASSOC_TYPE_QUERY, $userId]
            );
        }

        if ($ctx->intArg('submissionId') !== null) {
            $submission = $ctx->submission();
            $stages = $ctx->session->accessibleStages($context, $submission);
            $helper = self::accessHelper($ctx, $submission);
            $items = [];
            foreach ($queries->where('assoc_id', $submission->getId())->orderBy('seq')->get() as $query) {
                $participantIds = self::participantIds($query);
                if (self::visible($stages, $helper, $query, $participantIds, $userId)) {
                    $items[] = self::summary($query, $participantIds);
                }
            }
            return ['submissionId' => $submission->getId(), 'discussions' => $items];
        }

        // Across the journal: candidates in one query, then the same visibility rule as above.
        $queries->whereIn('assoc_id', DB::table('submissions')->where('context_id', $context->getId())->select('submission_id'));
        $seesAll = $ctx->session->canAccessUnassigned($context->getId());
        if (!$seesAll) {
            // Without a manager role the account sees discussions it takes part in, on submissions it works on.
            $queries->where(fn ($q) => $q
                ->whereHas('queryParticipants', fn ($p) => $p->where('user_id', $userId))
                ->orWhereIn('assoc_id', DB::table('stage_assignments')->where('user_id', $userId)->select('submission_id')));
        }
        $candidates = $queries->orderByDesc('last_activity')->orderByDesc('query_id')->get();

        $submissions = [];
        $access = [];
        $visible = [];
        foreach ($candidates as $query) {
            $submissionId = (int) $query->assocId;
            $submissions[$submissionId] ??= Repo::submission()->get($submissionId);
            $submission = $submissions[$submissionId];
            if (!$submission) {
                continue;
            }
            $participantIds = self::participantIds($query);
            if (!$seesAll) {
                $access[$submissionId] ??= [$ctx->session->accessibleStages($context, $submission), self::accessHelper($ctx, $submission)];
                if (!self::visible($access[$submissionId][0], $access[$submissionId][1], $query, $participantIds, $userId)) {
                    continue;
                }
            }
            $visible[] = [$query, $participantIds, $submission];
        }

        $count = min(100, max(1, $ctx->intArg('count', 30)));
        $page = array_slice($visible, max(0, $ctx->intArg('offset', 0)), $count);
        $items = [];
        foreach ($page as [$query, $participantIds, $submission]) {
            $items[] = [
                'submissionId' => $submission->getId(),
                'submissionTitle' => $submission->getCurrentPublication()?->getLocalizedFullTitle(),
            ] + self::summary($query, $participantIds);
        }
        return ['itemsMax' => count($visible), 'status' => $status, 'items' => $items];
    }

    /** @return int[] */
    protected static function participantIds(Query $query): array
    {
        return QueryParticipant::withQueryId($query->id)->pluck('user_id')->map(intval(...))->all();
    }

    /** As the discussion grid: a stage of the account's, and it manages the stage or takes part. */
    protected static function visible(array $stages, QueriesAccessHelper $helper, Query $query, array $participantIds, int $userId): bool
    {
        $stageId = (int) $query->stageId;
        return !empty($stages[$stageId]) && ($helper->getCanListAll($stageId) || in_array($userId, $participantIds, true));
    }

    protected static function summary(Query $query, array $participantIds): array
    {
        $notes = Note::withAssoc(Application::ASSOC_TYPE_QUERY, $query->id)->withSort(Note::NOTE_ORDER_DATE_CREATED, \PKP\db\DAO::SORT_DIRECTION_ASC)->get();
        $head = $notes->first();
        $last = $notes->last();
        return [
            'discussionId' => $query->id,
            'stage' => Formatter::stageName((int) $query->stageId),
            'subject' => $head?->title,
            'from' => $head ? Repo::user()->get((int) $head->userId, true)?->getFullName() : null,
            'participants' => array_values(array_filter(array_map(fn ($id) => Repo::user()->get($id, true)?->getFullName(), $participantIds))),
            'messages' => $notes->count(),
            'closed' => (bool) $query->closed,
            'lastActivity' => $last?->dateModified?->toDateTimeString() ?? $last?->dateCreated?->toDateTimeString(),
            'lastFrom' => $last ? Repo::user()->get((int) $last->userId, true)?->getFullName() : null,
        ];
    }

    public static function getDiscussion(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $query = self::discussion($ctx, $submission);
        $messages = [];
        foreach (Note::withAssoc(Application::ASSOC_TYPE_QUERY, $query->id)->withSort(Note::NOTE_ORDER_DATE_CREATED, \PKP\db\DAO::SORT_DIRECTION_ASC)->get() as $note) {
            $files = Repo::submissionFile()->getCollector()
                ->filterBySubmissionIds([$submission->getId()])
                ->filterByAssoc(PKPApplication::ASSOC_TYPE_NOTE, [$note->id])
                ->getMany();
            $messages[] = array_filter([
                'noteId' => $note->id,
                'title' => $note->title ?: null,
                'from' => Repo::user()->get((int) $note->userId, true)?->getFullName(),
                'date' => $note->dateCreated?->toDateTimeString(),
                'message' => $note->contents,
                'files' => array_values(array_map(FileTools::fileSummary(...), $files->all())),
            ], fn ($v) => $v !== null && $v !== []);
        }
        return [
            'discussionId' => $query->id,
            'stage' => Formatter::stageName((int) $query->stageId),
            'closed' => (bool) $query->closed,
            'participants' => array_values(array_filter(array_map(fn ($id) => Repo::user()->get((int) $id, true)?->getFullName(), QueryParticipant::withQueryId($query->id)->pluck('user_id')->all()))),
            'messages' => $messages,
        ];
    }

    public static function createDiscussion(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $stageId = $ctx->arg('stage') !== null ? Formatter::stageId($ctx->arg('stage')) : (int) $submission->getData('stageId');
        if (!$stageId) {
            throw ToolError::invalid('invalid_argument', 'Unknown stage.');
        }
        $ctx->session->requireStageRole($context, $submission, $stageId, ToolRegistry::EDITORS, 'Starting a discussion');
        if (!self::accessHelper($ctx, $submission)->getCanCreate($stageId)) {
            throw ToolError::denied('discussion_not_allowed', 'The account cannot start discussions on this stage.');
        }
        $subject = trim($ctx->requireString('subject'));
        $message = $ctx->requireString('message');

        // Participants must take part in the submission on that stage (as the discussion form offers).
        $allowed = [];
        foreach (StageAssignment::with(['userGroup.userGroupStages'])->withSubmissionIds([$submission->getId()])->get() as $assignment) {
            $stages = $assignment->userGroup?->userGroupStages->map(fn ($s) => (int) $s->stageId)->all() ?? [];
            if (in_array($stageId, $stages, true)) {
                $allowed[(int) $assignment->userId] = true;
            }
        }
        $participants = $ctx->intList('participantIds');
        $invalid = array_filter($participants, fn ($id) => !isset($allowed[$id]));
        if (!$participants || $invalid) {
            throw ToolError::invalid('invalid_participants', $participants ? 'Not participants of this stage: ' . implode(', ', $invalid) . '.' : 'At least one participant is required.');
        }
        $participants = array_values(array_unique(array_merge($participants, [$ctx->session->user->getId()])));
        $plan = [
            'stage' => Formatter::stageName($stageId),
            'participants' => array_values(array_map(fn ($id) => Repo::user()->get($id, true)?->getFullName(), $participants)),
            'subject' => $subject,
            'message' => $message,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Start the discussion \"{$subject}\" on submission {$submission->getId()}; every participant gets it by email.", $plan);
        }
        $queryId = Repo::query()->addQuery($submission->getId(), $stageId, $subject, $message, $ctx->session->user, array_values(array_diff($participants, [$ctx->session->user->getId()])), $context->getId());
        // addQuery() adds only the people it notifies: the sender takes part too, as in the form.
        if (!QueryParticipant::withQueryId($queryId)->withUserId($ctx->session->user->getId())->exists()) {
            QueryParticipant::create(['queryId' => $queryId, 'userId' => $ctx->session->user->getId()]);
        }
        return ['applied' => true, 'discussionId' => $queryId] + $plan;
    }

    public static function replyDiscussion(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $query = self::discussion($ctx, $submission);
        $message = $ctx->requireString('message');
        $user = $ctx->session->user;
        $participantIds = QueryParticipant::withQueryId($query->id)->pluck('user_id')->map(intval(...))->all();
        $head = Repo::note()->getHeadNote($query->id);
        $plan = [
            'discussion' => $head?->title,
            'notified' => array_values(array_filter(array_map(fn ($id) => $id === $user->getId() ? null : Repo::user()->get($id, true)?->getFullName(), $participantIds))),
            'reopens' => (bool) $query->closed,
            'message' => $message,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Reply to the discussion \"{$head?->title}\".", $plan);
        }

        // What QueryNoteForm::execute() and QueryNotesGridHandler::insertedNoteNotify() do.
        $note = Note::create([
            'assocType' => Application::ASSOC_TYPE_QUERY,
            'assocId' => $query->id,
            'userId' => $user->getId(),
            'contents' => $message,
        ]);
        if ($query->closed && $head && (int) $head->userId !== $user->getId()) {
            $query->closed = false;
            $query->save();
        }
        if (!in_array($user->getId(), $participantIds, true)) {
            QueryParticipant::create(['queryId' => $query->id, 'userId' => $user->getId()]);
            $participantIds[] = $user->getId();
        }

        $notificationManager = new NotificationManager();
        /** @var NotificationSubscriptionSettingsDAO $subscriptions */
        $subscriptions = DAORegistry::getDAO('NotificationSubscriptionSettingsDAO');
        foreach ($participantIds as $userId) {
            Notification::withAssoc(PKPApplication::ASSOC_TYPE_QUERY, $query->id)
                ->withUserId($userId)
                ->withType(Notification::NOTIFICATION_TYPE_QUERY_ACTIVITY)
                ->withContextId($context->getId())
                ->delete();
            if ($userId === $user->getId() || !($recipient = Repo::user()->get($userId))) {
                continue;
            }
            $notification = $notificationManager->createNotification($userId, Notification::NOTIFICATION_TYPE_QUERY_ACTIVITY, $context->getId(), PKPApplication::ASSOC_TYPE_QUERY, $query->id, Notification::NOTIFICATION_LEVEL_TASK);
            $blocked = $subscriptions->getNotificationSubscriptionSettings(NotificationSubscriptionSettingsDAO::BLOCKED_EMAIL_NOTIFICATION_KEY, $userId, $context->getId());
            if (!$notification || in_array(Notification::NOTIFICATION_TYPE_QUERY_ACTIVITY, $blocked)) {
                continue;
            }
            $mailable = (new StageMailer((int) $query->stageId))->mailable($context, $submission)
                ->sender($user)
                ->recipients([$recipient])
                ->subject(__('common.re') . ' ' . $head?->title)
                ->body($message)
                ->allowUnsubscribe($notification);
            Mail::send($mailable);
        }
        return ['applied' => true, 'noteId' => $note->id] + $plan;
    }

    public static function setStatus(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $query = self::discussion($ctx, $submission);
        if (!self::accessHelper($ctx, $submission)->getCanOpenClose($query)) {
            throw ToolError::denied('discussion_not_allowed', 'The account cannot close or reopen this discussion.');
        }
        $closed = $ctx->boolArg('closed');
        $plan = ['discussion' => Repo::note()->getHeadNote($query->id)?->title, 'closed' => $closed];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($closed ? 'Close' : 'Reopen') . ' the discussion.', $plan);
        }
        $query->closed = $closed;
        $query->save();
        return ['applied' => true] + $plan;
    }
}
