<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/CoAuthorParticipantsBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CoAuthorParticipantsBridge
 *
 * @brief coAuthorParticipants: turning the co-authors of a submission into participants (find
 *  or create the account, enrol it as author, assign it, email it) with the plugin's service,
 *  as a dry run or for real; its log; and retrying the emails that failed.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use Illuminate\Support\Facades\DB;

class CoAuthorParticipantsBridge extends Bridge
{
    public const NS = 'APP\\plugins\\generic\\coAuthorParticipants\\classes\\';

    public function folder(): string
    {
        return 'coAuthorParticipants';
    }

    public function settings(): array
    {
        return [
            'autoLink' => ['type' => 'bool', 'description' => 'Link co-authors automatically on new submissions.'],
            'sendEmail' => ['type' => 'bool', 'description' => 'Email each co-author added.'],
            'createAccounts' => ['type' => 'bool', 'description' => 'Create accounts for co-authors without one.'],
            'authorUserGroupId' => ['type' => 'int', 'description' => 'Author user group to enrol them in.'],
            'emailMaxAttempts' => ['type' => 'int', 'description' => 'Email attempts (1-10).'],
            'passwordLinkDays' => ['type' => 'int', 'description' => 'Days the password link is valid (1-30).'],
        ];
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'coauthors_sync',
                'Co-authors as participants',
                'coAuthorParticipants: make the co-authors of a submission participants of its workflow (finds or creates accounts, enrols them as authors, assigns them, emails them). dryRun=true reports what would happen.',
                'ojsbr',
                ['properties' => [
                    'submissionId' => ['type' => 'integer'],
                    'dryRun' => ['type' => 'boolean', 'description' => 'Default true.'],
                    'sendEmail' => ['type' => 'string', 'enum' => ['all', 'new', 'none'], 'description' => 'Who gets the email; default the journal setting.'],
                ], 'required' => ['submissionId']],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->sync($ctx),
                write: true,
            ),
            new ToolDefinition(
                'coauthors_log',
                'Co-author participation log',
                'coAuthorParticipants: what the plugin did for the co-authors of a submission (or of the journal): account created, assignment, email status and errors.',
                'ojsbr',
                ['properties' => [
                    'submissionId' => ['type' => 'integer'],
                    'emailStatus' => ['type' => 'string', 'enum' => ['pending', 'sending', 'sent', 'failed', 'suppressed']],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                ]],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->log($ctx),
            ),
            new ToolDefinition(
                'coauthors_retry_emails',
                'Retry co-author emails',
                'coAuthorParticipants: send again the co-author emails that failed (of a submission or of the journal).',
                'ojsbr',
                ['properties' => ['submissionId' => ['type' => 'integer']]],
                ToolRegistry::MANAGERS,
                fn (ToolContext $ctx, array $args) => $this->retry($ctx),
                write: true,
            ),
        ];
    }

    public function sync(ToolContext $ctx): array
    {
        $optionsClass = $this->requireClass(self::NS . 'SyncOptions');
        $submission = $ctx->submission();
        $plugin = $this->plugin();
        $contextId = $ctx->context()->getId();
        $service = $plugin->getService();
        if (!$service->isEligible($submission)) {
            throw ToolError::invalid('not_eligible', 'Only submissions in the workflow (queued or scheduled) are linked.');
        }
        $options = $optionsClass::fromJournalSettings($plugin, $contextId, $optionsClass::SOURCE_CLI);
        if ($ctx->arg('sendEmail')) {
            $options->sendEmail = in_array($ctx->arg('sendEmail'), ['all', 'new', 'none'], true) ? $ctx->arg('sendEmail') : $options->sendEmail;
        }
        $dryRun = $ctx->boolArg('dryRun', true) || !$ctx->confirmed();
        $options->dryRun = $dryRun;
        $result = $service->synchronizeSubmission($submission, $ctx->context(), $options)->toArray();
        if ($dryRun) {
            return $ctx->confirmed() ? ['dryRun' => true] + $result : $ctx->preview("Link the co-authors of submission {$submission->getId()} as participants.", $result);
        }
        return ['applied' => true] + $result;
    }

    public function log(ToolContext $ctx): array
    {
        $logClass = $this->requireClass(self::NS . 'ParticipantLog');
        $query = DB::table($logClass::TABLE)->where('context_id', $ctx->context()->getId());
        if ($id = $ctx->intArg('submissionId')) {
            $ctx->submission();
            $query->where('submission_id', $id);
        }
        if ($status = $ctx->arg('emailStatus')) {
            $query->where('email_status', (string) $status);
        }
        $rows = $query->orderByDesc($logClass::KEY)->limit(min(200, max(1, $ctx->intArg('count', 50))))->get()->map(fn ($r) => (array) $r)->all();
        return ['entries' => $rows];
    }

    public function retry(ToolContext $ctx): array
    {
        $logClass = $this->requireClass(self::NS . 'ParticipantLog');
        $plugin = $this->plugin();
        $contextId = $ctx->context()->getId();
        $submissionId = $ctx->intArg('submissionId');
        if ($submissionId) {
            $ctx->submission();
        }
        $log = new $logClass();
        $retryable = $log->getRetryable($contextId, $submissionId);
        if (!$retryable) {
            throw ToolError::invalid('nothing_to_retry', 'No failed co-author email to retry.');
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Send again ' . count($retryable) . ' co-author email(s).', ['entries' => array_map(fn ($r) => (array) $r, $retryable)]);
        }
        $results = [];
        foreach ($retryable as $row) {
            $id = (int) ($row->{$logClass::KEY} ?? 0);
            $log->resetForRetry($id);
            $results[$id] = $plugin->getNotificationService()->send($id, (int) $plugin->getJournalSetting($contextId, 'emailMaxAttempts'), (int) $plugin->getJournalSetting($contextId, 'passwordLinkDays'));
        }
        return ['applied' => true, 'results' => $results];
    }
}
