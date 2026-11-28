<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/NewsletterBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class NewsletterBridge
 *
 * @brief ojs-ojsbr-newsletter: newsletters of the journal (drafts per language, audience by
 *  role, recipients, sends with their counters), with the plugin's own services. Only roles the
 *  plugin allows reach it; sending always needs confirmation.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class NewsletterBridge extends Bridge
{
    public const NS = 'APP\\plugins\\generic\\ojsOjsbrNewsletter\\classes\\';

    public function folder(): string
    {
        return 'ojsOjsbrNewsletter';
    }

    public function settings(): array
    {
        return [
            'method' => ['type' => 'string', 'description' => 'smtp or ses.'],
            'batchSize' => ['type' => 'int', 'description' => 'Emails per batch.'],
            'batchInterval' => ['type' => 'int', 'description' => 'Seconds between batches.'],
            'maxAttempts' => ['type' => 'int', 'description' => 'Attempts per recipient.'],
            'allowedRoles' => ['type' => 'object', 'description' => 'Role ids that may use newsletters.'],
            'smtpFrom' => ['type' => 'string', 'description' => 'Sender address (SMTP).'],
            'smtpReplyTo' => ['type' => 'string', 'description' => 'Reply-to (SMTP).'],
        ];
    }

    public function tools(): array
    {
        $id = ['type' => 'integer', 'description' => 'Newsletter id (newsletter_list).'];
        return [
            new ToolDefinition('newsletter_list', 'List newsletters',
                'ojs-ojsbr-newsletter: newsletters of the journal (draft, sending, done, cancelled) and their sends with counters (sent, failed, pending, unsubscribed).',
                'ojsbr', ['properties' => []], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->list($ctx)),
            new ToolDefinition('newsletter_get', 'Read newsletter',
                'ojs-ojsbr-newsletter: a newsletter with its audience, filters, contents per language and sends.',
                'ojsbr', ['properties' => ['newsletterId' => $id], 'required' => ['newsletterId']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->get($ctx)),
            new ToolDefinition('newsletter_save_draft', 'Write newsletter draft',
                'ojs-ojsbr-newsletter: create or change a draft: internal title, audience (role ids, or allEligible), filters, and contents per locale (subject, html, text, senderName, replyTo).',
                'ojsbr', ['properties' => [
                    'newsletterId' => ['type' => 'integer', 'description' => 'Omit to create a draft.'],
                    'internalTitle' => ['type' => 'string'],
                    'roles' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Role ids of the audience (e.g. 65536 authors, 4096 reviewers, 1048576 readers).'],
                    'allEligible' => ['type' => 'boolean'],
                    'filterLocale' => ['type' => 'string'],
                    'registeredAfter' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
                    'scheduledAt' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM.'],
                    'contents' => ['type' => 'object', 'description' => 'locale => {subject, html, text, senderName, replyTo}.'],
                ], 'required' => ['internalTitle', 'contents']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->save($ctx), write: true),
            new ToolDefinition('newsletter_recipients', 'Count newsletter recipients',
                'ojs-ojsbr-newsletter: how many people a newsletter would reach now (unsubscribed and suppressed addresses left out), with a sample.',
                'ojsbr', ['properties' => ['newsletterId' => $id], 'required' => ['newsletterId']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->recipients($ctx)),
            new ToolDefinition('newsletter_send', 'Send newsletter',
                'ojs-ojsbr-newsletter: start sending a draft to its audience (first batch now, the rest by the plugin\'s queue). Cannot be undone.',
                'ojsbr', ['properties' => ['newsletterId' => $id], 'required' => ['newsletterId']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->send($ctx), write: true, destructive: true),
            new ToolDefinition('newsletter_cancel', 'Cancel newsletter',
                'ojs-ojsbr-newsletter: cancel a draft or a send in progress.',
                'ojsbr', ['properties' => ['newsletterId' => $id], 'required' => ['newsletterId']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->cancel($ctx), write: true, destructive: true),
        ];
    }

    protected function dao(ToolContext $ctx): object
    {
        $class = $this->requireClass(self::NS . 'NewsletterDAO');
        $plugin = $this->plugin();
        $allowed = array_map('intval', (array) ($plugin->settings($ctx->context()->getId())['allowedRoles'] ?? []));
        if ($allowed && !array_intersect($allowed, $ctx->session->rolesIn($ctx->context()->getId())) && !$ctx->session->isSiteAdmin()) {
            throw ToolError::denied('role_required', 'The newsletter plugin of this journal does not allow the account\'s roles.');
        }
        return new $class();
    }

    protected function message(ToolContext $ctx, object $dao): array
    {
        $message = $dao->message($ctx->requireInt('newsletterId'), $ctx->context()->getId());
        if (!$message) {
            throw ToolError::notFound('Newsletter');
        }
        return $message;
    }

    public function list(ToolContext $ctx): array
    {
        $dao = $this->dao($ctx);
        $id = $ctx->context()->getId();
        return ['newsletters' => array_values($dao->messages($id)), 'sends' => array_values($dao->sends($id))];
    }

    public function get(ToolContext $ctx): array
    {
        $dao = $this->dao($ctx);
        $message = $this->message($ctx, $dao);
        $id = (int) $message['newsletter_message_id'];
        return ['newsletter' => $message, 'contents' => array_values($dao->contents($id)),
            'sends' => array_values(array_filter($dao->sends($ctx->context()->getId()), fn ($s) => (int) ($s['newsletter_message_id'] ?? 0) === $id))];
    }

    public function save(ToolContext $ctx): array
    {
        $dao = $this->dao($ctx);
        $serviceClass = self::NS . 'services\\NewsletterService';
        $existing = $ctx->intArg('newsletterId') ? $this->message($ctx, $dao) : null;
        $contents = (array) $ctx->arg('contents', []);
        if (!$contents) {
            throw ToolError::invalid('missing_argument', '"contents" needs at least one locale.');
        }
        // The plugin's service reads a form: its fields are given as request values.
        $vars = [
            'internalTitle' => $ctx->requireString('internalTitle'),
            'scheduledAt' => (string) $ctx->arg('scheduledAt', ''),
            'roles' => $ctx->intList('roles'),
            'allEligible' => $ctx->boolArg('allEligible') ? 1 : 0,
            'filterLocale' => (string) $ctx->arg('filterLocale', ''),
            'registeredAfter' => (string) $ctx->arg('registeredAfter', ''),
            'useAllContexts' => 0,
            'contentLocales' => array_keys($contents),
        ];
        foreach ($contents as $locale => $content) {
            $content = (array) $content;
            $vars["subject_{$locale}"] = (string) ($content['subject'] ?? '');
            $vars["htmlBody_{$locale}"] = (string) ($content['html'] ?? '');
            $vars["textBody_{$locale}"] = (string) ($content['text'] ?? '');
            $vars["senderName_{$locale}"] = (string) ($content['senderName'] ?? '');
            $vars["replyTo_{$locale}"] = (string) ($content['replyTo'] ?? '');
        }
        if ($existing && $existing['status'] !== 'draft') {
            throw ToolError::invalid('not_a_draft', 'Only drafts can be changed.');
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview(($existing ? 'Change' : 'Create') . ' the newsletter draft "' . $vars['internalTitle'] . '".', ['audience' => ['roles' => $vars['roles'], 'allEligible' => (bool) $vars['allEligible']], 'locales' => array_keys($contents)]);
        }
        $ctx->requestVars = $vars;
        $id = $ctx->asAgent(fn () => (new $serviceClass())->saveFromRequest(Application::get()->getRequest(), $ctx->context()->getId(), $ctx->session->user->getId(), $existing ? (int) $existing['newsletter_message_id'] : null));
        return ['applied' => true, 'newsletterId' => $id];
    }

    public function recipients(ToolContext $ctx): array
    {
        $dao = $this->dao($ctx);
        $message = $this->message($ctx, $dao);
        $class = self::NS . 'services\\RecipientService';
        $recipients = (new $class())->eligibleRecipients($ctx->context()->getId(), $message);
        return ['count' => count($recipients), 'validAudience' => $class::hasValidSegment($message), 'sample' => array_slice(array_values($recipients), 0, 10)];
    }

    public function send(ToolContext $ctx): array
    {
        $dao = $this->dao($ctx);
        $message = $this->message($ctx, $dao);
        $class = self::NS . 'services\\RecipientService';
        if (!$class::hasValidSegment($message)) {
            throw ToolError::invalid('no_audience', 'The newsletter has no audience: set roles or allEligible.');
        }
        if ($message['status'] !== 'draft') {
            throw ToolError::invalid('not_a_draft', 'Only a draft can be sent.');
        }
        $service = new $class();
        $count = count($service->eligibleRecipients($ctx->context()->getId(), $message));
        if (!$ctx->confirmed()) {
            return $ctx->preview("Send the newsletter \"{$message['internal_title']}\" to {$count} recipient(s). This cannot be undone.", ['recipients' => $count]);
        }
        $plugin = $this->plugin();
        $sendId = $service->freezeQueue((int) $message['newsletter_message_id'], $ctx->context()->getId(), $plugin->settings($ctx->context()->getId())['method']);
        $first = $service->processSend($plugin, $sendId, $ctx->context()->getId());
        return ['applied' => true, 'sendId' => $sendId, 'recipients' => $count, 'firstBatch' => $first];
    }

    public function cancel(ToolContext $ctx): array
    {
        $dao = $this->dao($ctx);
        $message = $this->message($ctx, $dao);
        if (!$ctx->confirmed()) {
            return $ctx->preview("Cancel the newsletter \"{$message['internal_title']}\".", ['status' => $message['status']]);
        }
        $class = self::NS . 'services\\NewsletterService';
        (new $class())->cancel((int) $message['newsletter_message_id'], $ctx->context()->getId());
        return ['applied' => true];
    }
}
