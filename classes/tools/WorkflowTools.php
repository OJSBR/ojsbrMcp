<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/WorkflowTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class WorkflowTools
 *
 * @brief Moving a submission through the workflow: editorial decisions and the participants of
 *  each stage. Everything goes through the core: the decision is checked by the core's
 *  DecisionAllowedPolicy, validated by Repo::decision()->validate() and recorded by
 *  Repo::decision()->add() with the emails of the decision's own steps (the same ones the
 *  decision page shows); participants are added with the core's AddParticipantForm.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\decision\Decision;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Submission;
use PKP\controllers\grid\users\stageParticipant\form\AddParticipantForm;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\decision\DecisionType;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\notification\Notification;
use PKP\security\authorization\AuthorizationPolicy;
use PKP\security\authorization\internal\DecisionAllowedPolicy;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submission\reviewRound\ReviewRoundDAO;
use PKP\userGroup\relationships\UserGroupStage;

class WorkflowTools
{
    /** Decisions by name. */
    public const DECISIONS = [
        'accept' => Decision::ACCEPT,
        'decline' => Decision::DECLINE,
        'initial_decline' => Decision::INITIAL_DECLINE,
        'send_to_review' => Decision::EXTERNAL_REVIEW,
        'skip_review' => Decision::SKIP_EXTERNAL_REVIEW,
        'request_revisions' => Decision::PENDING_REVISIONS,
        'resubmit_for_review' => Decision::RESUBMIT,
        'new_review_round' => Decision::NEW_EXTERNAL_ROUND,
        'cancel_review_round' => Decision::CANCEL_REVIEW_ROUND,
        'send_to_production' => Decision::SEND_TO_PRODUCTION,
        'back_from_copyediting' => Decision::BACK_FROM_COPYEDITING,
        'back_from_production' => Decision::BACK_FROM_PRODUCTION,
        'revert_decline' => Decision::REVERT_DECLINE,
        'revert_initial_decline' => Decision::REVERT_INITIAL_DECLINE,
        'recommend_accept' => Decision::RECOMMEND_ACCEPT,
        'recommend_revisions' => Decision::RECOMMEND_PENDING_REVISIONS,
        'recommend_resubmit' => Decision::RECOMMEND_RESUBMIT,
        'recommend_decline' => Decision::RECOMMEND_DECLINE,
    ];

    public const REVERTS = [Decision::REVERT_DECLINE, Decision::REVERT_INITIAL_DECLINE];

    public static function decisionName(int $decision): string
    {
        $name = array_search($decision, self::DECISIONS, true);
        return $name === false ? (string) $decision : $name;
    }

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        $email = [
            'type' => 'object',
            'description' => 'Email of one step of the decision, by step id (e.g. notifyAuthors, notifyReviewers). Omit to use the journal template.',
            'properties' => [
                'send' => ['type' => 'boolean', 'description' => 'false skips this email (only for steps that can be skipped).'],
                'template' => ['type' => 'string', 'description' => 'Email template key (one of the step\'s templates in the preview).'],
                'subject' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'HTML. Template variables such as {$recipientName} are filled when sending.'],
                'recipients' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'User IDs, only for steps whose recipients can change (e.g. notifyReviewers); default all.'],
            ],
        ];
        return [
            new ToolDefinition(
                'record_decision',
                'Record editorial decision',
                'Record an editorial decision on a submission (send to review, request revisions, accept, decline, send to production, recommendations...). The decision must belong to the current stage; get_submission_workflow lists the ones the account may take now. Sends the decision emails of the journal unless skipped, and copies the selected files to the next stage.',
                'workflow',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'decision' => ['type' => 'string', 'enum' => array_keys(self::DECISIONS)],
                    'reviewRoundId' => ['type' => 'integer', 'description' => 'Review round of a decision taken in review; default the current round.'],
                    'emails' => ['type' => 'object', 'description' => 'Per step id (see the preview): send, template, subject, body.', 'additionalProperties' => $email],
                    'promoteFileIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Files copied to the next stage; default the files the journal selects by default (see the preview).'],
                ], 'required' => ['submissionId', 'decision']],
                ToolRegistry::DECIDERS,
                self::recordDecision(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'assign_participant',
                'Assign participant',
                'Assign a user to a submission in a user group (editor, section editor, copyeditor, layout editor, proofreader...) or change the options of an existing assignment. The user must belong to the user group, and the group must take part in the stage. Optionally sends the user a message (opens a discussion).',
                'workflow',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'userId' => ['type' => 'integer'],
                    'userGroupId' => ['type' => 'integer', 'description' => 'See get_journal userGroups.'],
                    'stage' => ['type' => 'string', 'enum' => array_values(Formatter::STAGES), 'description' => 'Stage the assignment is made from; default the current stage.'],
                    'recommendOnly' => ['type' => 'boolean', 'description' => 'Editors only: can recommend but not decide.'],
                    'canChangeMetadata' => ['type' => 'boolean', 'description' => 'May edit the publication metadata.'],
                    'message' => ['type' => 'string', 'description' => 'Optional message to the user (HTML), sent with the stage template.'],
                    'template' => ['type' => 'string', 'description' => 'Email template key for the message, e.g. EDITOR_ASSIGN, COPYEDIT_REQUEST, LAYOUT_REQUEST.'],
                ], 'required' => ['submissionId', 'userId', 'userGroupId']],
                ToolRegistry::DECIDERS,
                self::assignParticipant(...),
                write: true,
            ),
            new ToolDefinition(
                'remove_participant',
                'Remove participant',
                'Remove a participant assignment (stageAssignmentId from get_submission_workflow).',
                'workflow',
                ['properties' => ['submissionId' => $submissionId, 'stageAssignmentId' => ['type' => 'integer']], 'required' => ['submissionId', 'stageAssignmentId']],
                ToolRegistry::DECIDERS,
                self::removeParticipant(...),
                write: true,
                destructive: true,
            ),
        ];
    }

    /** Whether the core's own policy lets the account record this decision type. */
    public static function decisionAllowed(ToolContext $ctx, Submission $submission, DecisionType $type): bool
    {
        if ($type->getStageId() !== (int) $submission->getData('stageId')) {
            return false;
        }
        $policy = new DecisionAllowedPolicy($ctx->session->user);
        $policy->addAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION, $submission);
        $policy->addAuthorizedContextObject(Application::ASSOC_TYPE_DECISION_TYPE, $type);
        $policy->addAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES, $ctx->session->rolesIn($ctx->context()->getId()));
        return $policy->effect() === AuthorizationPolicy::AUTHORIZATION_PERMIT;
    }

    /** Decisions of the current stage the account may take, as names and labels. */
    public static function availableDecisions(ToolContext $ctx, Submission $submission): array
    {
        if ((int) $submission->getData('status') === Submission::STATUS_PUBLISHED) {
            return [];
        }
        $declined = (int) $submission->getData('status') === Submission::STATUS_DECLINED;
        $available = [];
        foreach (Repo::decision()->getDecisionTypes() as $type) {
            $isRevert = in_array($type->getDecision(), self::REVERTS, true);
            if ($declined !== $isRevert || !isset(array_flip(self::DECISIONS)[$type->getDecision()])) {
                continue;
            }
            if (self::decisionAllowed($ctx, $submission, $type)) {
                $available[] = ['decision' => self::decisionName($type->getDecision()), 'label' => $type->getLabel()];
            }
        }
        return $available;
    }

    public static function recordDecision(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $user = $ctx->session->user;

        $name = (string) $ctx->arg('decision', '');
        if (!isset(self::DECISIONS[$name])) {
            throw ToolError::invalid('invalid_argument', '"decision" must be one of: ' . implode(', ', array_keys(self::DECISIONS)) . '.');
        }
        $type = Repo::decision()->getDecisionType(self::DECISIONS[$name]);
        if (!$type) {
            throw ToolError::invalid('decision_unavailable', "The decision {$name} does not exist in this application.");
        }
        if ((int) $submission->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::denied('already_published', 'A decision cannot be recorded on a published submission.');
        }
        if ($type->getStageId() !== (int) $submission->getData('stageId')) {
            throw ToolError::invalid('decision_not_in_stage', "The decision {$name} belongs to the " . Formatter::stageName($type->getStageId()) . ' stage; the submission is in ' . Formatter::stageName((int) $submission->getData('stageId')) . '.');
        }
        if (!self::decisionAllowed($ctx, $submission, $type)) {
            throw ToolError::denied('decision_not_allowed', "The account may not record the decision {$name} on this submission (not assigned to this stage as a deciding editor, or recommend-only).");
        }

        $reviewRound = null;
        if (in_array($type->getStageId(), [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW], true)) {
            $reviewRound = ReviewTools::reviewRound($submission, $ctx->intArg('reviewRoundId'), $type->getStageId());
        }

        $steps = $type->getSteps($submission, $context, $user, $reviewRound);
        $emailArgs = is_array($ctx->arg('emails')) ? $ctx->arg('emails') : [];
        $actions = [];
        $plan = ['decision' => $name, 'label' => $type->getLabel(), 'description' => strip_tags($type->getDescription()), 'emails' => [], 'promoteFiles' => null];
        $promote = null;

        foreach ($steps?->getState() ?? [] as $step) {
            if ($step->type === 'email') {
                $override = is_array($emailArgs[$step->id] ?? null) ? $emailArgs[$step->id] : [];
                $send = !array_key_exists('send', $override) || filter_var($override['send'], FILTER_VALIDATE_BOOLEAN);
                if (!$send && !$step->canSkip) {
                    throw ToolError::invalid('email_required', "The email {$step->id} of this decision cannot be skipped.");
                }
                $templates = [];
                foreach ($step->emailTemplates as $template) {
                    $templates[$template['key']] = $template;
                }
                $key = (string) ($override['template'] ?? $step->initialTemplateKey);
                if (!isset($templates[$key])) {
                    throw ToolError::invalid('invalid_template', "Template {$key} is not available for the email {$step->id}. Available: " . implode(', ', array_keys($templates)) . '.');
                }
                $locale = $step->locale;
                $subject = (string) ($override['subject'] ?? Formatter::localized($templates[$key]['subject'] ?? null, $locale) ?? '');
                $body = (string) ($override['body'] ?? Formatter::localized($templates[$key]['body'] ?? null, $locale) ?? '');
                $recipients = array_map(fn ($option) => (int) $option['value'], $step->recipientOptions);
                if (isset($override['recipients']) && is_array($override['recipients'])) {
                    if (!$step->canChangeRecipients) {
                        throw ToolError::invalid('fixed_recipients', "The recipients of the email {$step->id} cannot be changed.");
                    }
                    $chosen = array_values(array_unique(array_map(intval(...), $override['recipients'])));
                    if ($unknown = array_diff($chosen, $recipients)) {
                        throw ToolError::invalid('invalid_recipients', "Not possible recipients of {$step->id}: " . implode(', ', $unknown) . '.');
                    }
                    $recipients = $chosen;
                }
                $names = [];
                foreach ($step->recipientOptions as $option) {
                    if (in_array((int) $option['value'], $recipients, true)) {
                        $names[] = $option['label'];
                    }
                }

                $plan['emails'][] = [
                    'step' => $step->id,
                    'name' => $step->name,
                    'send' => $send,
                    'canSkip' => (bool) $step->canSkip,
                    'recipients' => $names,
                    'canChangeRecipients' => (bool) $step->canChangeRecipients,
                    'template' => $key,
                    'availableTemplates' => array_keys($templates),
                    'subject' => $subject,
                    'body' => $body,
                ];
                if ($send && $recipients) {
                    $actions[] = ['id' => $step->id, 'recipients' => $recipients, 'subject' => $subject, 'body' => $body, 'locale' => $locale, 'attachments' => []];
                }
            } elseif ($step->type === 'promoteFiles') {
                $files = [];
                foreach ($step->lists as $list) {
                    foreach ($list['files'] as $file) {
                        $files[(int) $file['id']] = ['fileId' => (int) $file['id'], 'name' => Formatter::localized($file['name'] ?? null), 'list' => $list['name']];
                    }
                }
                $requested = $ctx->arg('promoteFileIds');
                $selected = is_array($requested) ? $ctx->intList('promoteFileIds') : array_map(intval(...), $step->selected);
                $unknown = array_diff($selected, array_keys($files));
                if ($unknown) {
                    throw ToolError::invalid('invalid_file', 'These files cannot be promoted by this decision: ' . implode(', ', $unknown) . '.');
                }
                $promote = ['to' => (int) $step->to, 'fileIds' => $selected];
                $plan['promoteFiles'] = ['toFileStage' => FileTools::fileStageName((int) $step->to), 'selected' => $selected, 'available' => array_values($files)];
            }
        }

        $params = [
            'decision' => $type->getDecision(),
            'submissionId' => $submission->getId(),
            'dateDecided' => Core::getCurrentDate(),
            'editorId' => $user->getId(),
            'stageId' => $type->getStageId(),
            'actions' => $actions,
        ];
        if ($reviewRound) {
            $params['reviewRoundId'] = $reviewRound->getId();
        }
        $errors = Repo::decision()->validate($params, $type, $submission, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the decision: ' . self::flattenErrors($errors), $errors);
        }

        if (!$ctx->confirmed()) {
            return $ctx->preview("Record the decision \"{$type->getLabel()}\" on submission {$submission->getId()}.", $plan);
        }

        $decision = Repo::decision()->newDataObject($params);
        $decisionId = Repo::decision()->add($decision);

        $copied = [];
        if ($promote && $promote['fileIds']) {
            $submission = Repo::submission()->get($submission->getId());
            $toReviewRoundId = null;
            if (in_array($promote['to'], Repo::submissionFile()->reviewFileStages, true)) {
                /** @var ReviewRoundDAO $reviewRoundDao */
                $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
                $toReviewRoundId = $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), (int) $submission->getData('stageId'))?->getId();
            }
            foreach ($promote['fileIds'] as $fileId) {
                $file = Repo::submissionFile()->get($fileId);
                if ($file && (int) $file->getData('submissionId') === $submission->getId()) {
                    $copied[] = Repo::submissionFile()->copy($file, $promote['to'], $toReviewRoundId);
                }
            }
        }

        $submission = Repo::submission()->get($submission->getId());
        return [
            'applied' => true,
            'decisionId' => $decisionId,
            'decision' => $name,
            'emailsSent' => array_column($actions, 'id'),
            'copiedFileIds' => $copied,
            'submission' => ['stage' => Formatter::stageName((int) $submission->getData('stageId')), 'status' => Formatter::statusName((int) $submission->getData('status'))],
        ];
    }

    public static function flattenErrors(array $errors): string
    {
        $messages = [];
        array_walk_recursive($errors, function ($message, $key) use (&$messages) {
            $messages[] = is_string($message) ? $message : json_encode($message);
        });
        return mb_substr(implode(' ', array_unique($messages)), 0, 500);
    }

    public static function assignParticipant(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $stageId = $ctx->arg('stage') !== null ? Formatter::stageId($ctx->arg('stage')) : (int) $submission->getData('stageId');
        if (!$stageId) {
            throw ToolError::invalid('invalid_argument', 'Unknown stage.');
        }
        $ctx->session->requireStageRole($context, $submission, $stageId, ToolRegistry::DECIDERS, 'Assigning participants');

        $userGroupId = $ctx->requireInt('userGroupId');
        $userId = $ctx->requireInt('userId');
        $userGroup = Repo::userGroup()->get($userGroupId);
        if (!$userGroup || (int) $userGroup->contextId !== $context->getId()) {
            throw ToolError::invalid('invalid_user_group', 'User group not found in this journal.');
        }
        if (UserGroupStage::withStageId($stageId)->withUserGroupId($userGroupId)->get()->isEmpty()) {
            throw ToolError::invalid('group_not_in_stage', 'This user group does not take part in the ' . Formatter::stageName($stageId) . ' stage.');
        }
        $assignee = Repo::user()->get($userId);
        if (!$assignee || !Repo::user()->getCollector()->filterByUserIds([$userId])->filterByUserGroupIds([$userGroupId])->filterByContextIds([$context->getId()])->getCount()) {
            throw ToolError::invalid('user_not_in_group', 'The user does not belong to this user group in this journal.');
        }
        if (in_array((int) $userGroup->roleId, [Role::ROLE_ID_AUTHOR, Role::ROLE_ID_REVIEWER, Role::ROLE_ID_READER], true)) {
            throw ToolError::invalid('invalid_user_group', 'Authors are added as contributors and reviewers through assign_reviewer.');
        }

        $existing = StageAssignment::withSubmissionIds([$submission->getId()])->withUserId($userId)->withUserGroupId($userGroupId)->first();
        if ($existing && !Validation::canEditParticipant($ctx->session->user, $submission, $existing)) {
            throw ToolError::denied('participant_not_editable', 'The account may not change this assignment.');
        }

        $isEditor = in_array((int) $userGroup->roleId, [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR], true);
        $plan = [
            'action' => $existing ? 'update' : 'assign',
            'user' => Formatter::user($assignee),
            'userGroup' => $userGroup->getLocalizedData('name'),
            'stage' => Formatter::stageName($stageId),
            'recommendOnly' => $isEditor ? $ctx->boolArg('recommendOnly', (bool) ($existing?->recommendOnly ?? $userGroup->recommendOnly)) : false,
            'canChangeMetadata' => (int) $userGroup->roleId === Role::ROLE_ID_MANAGER ? true : $ctx->boolArg('canChangeMetadata', (bool) ($existing?->canChangeMetadata ?? $userGroup->permitMetadataEdit)),
            'message' => $ctx->arg('message') !== null ? 'sent with template ' . ($ctx->arg('template') ?: 'of the stage') : 'none',
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($existing ? 'Update' : 'Assign') . " {$assignee->getFullName()} as {$plan['userGroup']} on submission {$submission->getId()}.", $plan);
        }

        $form = new AddParticipantForm($submission, $stageId, $existing?->id);
        $form->setData('userGroupId', $userGroupId);
        $form->setData('userId', $userId);
        $form->setData('recommendOnly', $plan['recommendOnly']);
        $form->setData('canChangeMetadata', $plan['canChangeMetadata']);
        if (($message = $ctx->arg('message')) !== null && trim((string) $message) !== '') {
            $form->setData('message', (string) $message);
            $form->setData('template', (string) ($ctx->arg('template') ?: ''));
        }
        [, , $stageAssignmentId] = $form->execute();

        // What the participants grid does after saving (StageParticipantGridHandler::saveParticipant).
        $request = Application::get()->getRequest();
        $notificationMgr = new NotificationManager();
        if ((int) $userGroup->roleId === Role::ROLE_ID_MANAGER) {
            $notificationMgr->updateNotification($request, $notificationMgr->getDecisionStageNotifications(), null, Application::ASSOC_TYPE_SUBMISSION, $submission->getId());
        }
        foreach (Application::getApplicationStages() as $workingStageId) {
            $hasEditors = StageAssignment::withSubmissionIds([$submission->getId()])->withStageIds([$workingStageId])->withRoleIds([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR])->exists();
            if ($hasEditors) {
                Notification::withAssoc(Application::ASSOC_TYPE_SUBMISSION, $submission->getId())->withType(Notification::NOTIFICATION_TYPE_EDITOR_ASSIGNMENT_REQUIRED)->delete();
            }
        }
        if (!$existing) {
            Repo::eventLog()->add(Repo::eventLog()->newDataObject([
                'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
                'assocId' => $submission->getId(),
                'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_ADD_PARTICIPANT,
                'userId' => $ctx->session->user->getId(),
                'message' => 'submission.event.participantAdded',
                'isTranslated' => false,
                'dateLogged' => Core::getCurrentDate(),
                'userFullName' => $assignee->getFullName(),
                'username' => $assignee->getUsername(),
                'userGroupName' => $userGroup->name,
            ]));
        }

        return ['applied' => true, 'stageAssignmentId' => (int) $stageAssignmentId] + $plan;
    }

    public static function removeParticipant(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $assignment = StageAssignment::find($ctx->requireInt('stageAssignmentId'));
        if (!$assignment || (int) $assignment->submissionId !== $submission->getId()) {
            throw ToolError::notFound('Participant assignment');
        }
        $ctx->session->requireStageRole($context, $submission, (int) $submission->getData('stageId'), ToolRegistry::DECIDERS, 'Removing participants');
        if (!Validation::canEditParticipant($ctx->session->user, $submission, $assignment)) {
            throw ToolError::denied('participant_not_editable', 'The account may not remove this assignment.');
        }
        $assignee = Repo::user()->get((int) $assignment->userId, true);
        $userGroup = Repo::userGroup()->get((int) $assignment->userGroupId);
        $plan = ['user' => Formatter::user($assignee), 'userGroup' => $userGroup?->getLocalizedData('name')];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Remove {$assignee?->getFullName()} ({$plan['userGroup']}) from submission {$submission->getId()}.", $plan);
        }

        $assignment->delete();
        $request = Application::get()->getRequest();
        $notificationMgr = new NotificationManager();
        $notificationMgr->updateNotification($request, $notificationMgr->getDecisionStageNotifications(), null, Application::ASSOC_TYPE_SUBMISSION, $submission->getId());
        $notificationMgr->updateNotification($request, [
            Notification::NOTIFICATION_TYPE_ASSIGN_COPYEDITOR,
            Notification::NOTIFICATION_TYPE_AWAITING_COPYEDITS,
            Notification::NOTIFICATION_TYPE_ASSIGN_PRODUCTIONUSER,
            Notification::NOTIFICATION_TYPE_AWAITING_REPRESENTATIONS,
        ], null, Application::ASSOC_TYPE_SUBMISSION, $submission->getId());
        Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_REMOVE_PARTICIPANT,
            'userId' => $ctx->session->user->getId(),
            'message' => 'submission.event.participantRemoved',
            'isTranslated' => false,
            'dateLogged' => Core::getCurrentDate(),
            'userFullName' => $assignee?->getFullName(),
            'username' => $assignee?->getUsername(),
            'userGroupName' => $userGroup?->name,
        ]));

        return ['applied' => true] + $plan;
    }
}
