<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/SubmissionDateBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionDateBridge
 *
 * @brief ojsbrSubmissionDate: correcting the submission date of a submission (time kept, no
 *  future dates, logged), through the plugin's own changeDate().
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class SubmissionDateBridge extends Bridge
{
    public function folder(): string
    {
        return 'ojsbrSubmissionDate';
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'set_submission_date',
            'Change submission date',
            'ojsbrSubmissionDate: correct the date a submission was submitted (YYYY-MM-DD; the time is kept, future dates are refused; the change is logged).',
            'ojsbr',
            ['properties' => ['submissionId' => ['type' => 'integer'], 'date' => ['type' => 'string']], 'required' => ['submissionId', 'date']],
            ToolRegistry::DECIDERS,
            fn (ToolContext $ctx, array $args) => $this->change($ctx),
            write: true,
        )];
    }

    public function change(ToolContext $ctx): array
    {
        $submission = $ctx->submission();
        $plugin = $this->plugin();
        if (!$plugin->canChangeDates($ctx->session->user, $ctx->context()->getId())) {
            throw ToolError::denied('role_required', 'Only managers and section editors change submission dates.');
        }
        if (!$submission->getData('dateSubmitted') || $submission->getData('submissionProgress')) {
            throw ToolError::invalid('not_submitted', 'The submission has not been submitted yet.');
        }
        $date = $ctx->requireString('date');
        $class = $this->requireClass('APP\\plugins\\generic\\ojsbrSubmissionDate\\classes\\SubmittedDate');
        $composed = $class::compose($date, $submission->getData('dateSubmitted'), date('Y-m-d'));
        if ($composed['error'] !== null) {
            throw ToolError::invalid('invalid_date', 'Refused by the plugin: ' . $composed['error']);
        }
        $plan = ['before' => $submission->getData('dateSubmitted'), 'after' => $composed['value']];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change the submission date of submission {$submission->getId()}.", $plan);
        }
        $response = $plugin->changeDate($submission, $date, Application::get()->getRequest());
        return ['applied' => true] + $plan + ['response' => $response->getData(true)];
    }
}
