<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ReviewerMagicLinkBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewerMagicLinkBridge
 *
 * @brief ojsbrReviewerMagicLink: the audit of one-click reviewer logins (who, when, from where)
 *  and the link of a review assignment (validity, uses).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use Illuminate\Support\Facades\DB;

class ReviewerMagicLinkBridge extends Bridge
{
    public function folder(): string
    {
        return 'ojsbrReviewerMagicLink';
    }

    public function settings(): array
    {
        return [
            'validityDays' => ['type' => 'int', 'description' => 'Days the reviewer link stays valid (1-365).'],
            'autoLogin' => ['type' => 'bool', 'description' => 'The link logs the reviewer in.'],
            'allowAuthor' => ['type' => 'bool', 'description' => 'Also people who are authors.'],
            'allowReader' => ['type' => 'bool', 'description' => 'Also people who are readers.'],
            'confirmPage' => ['type' => 'bool', 'description' => 'Show a confirmation page first.'],
        ];
    }

    public function tools(): array
    {
        return [new ToolDefinition('reviewer_link_audit', 'Reviewer link audit',
            'ojsbrReviewerMagicLink: recent one-click reviewer logins (reviewer, review assignment, date, IP, browser) and mail-scanner requests ignored; with reviewAssignmentId, that link\'s validity and uses.',
            'ojsbr', ['properties' => ['reviewAssignmentId' => ['type' => 'integer'], 'limit' => ['type' => 'integer', 'maximum' => 200]]],
            ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->audit($ctx))];
    }

    public function audit(ToolContext $ctx): array
    {
        $class = $this->requireClass('APP\\plugins\\generic\\ojsbrReviewerMagicLink\\classes\\LinkStore');
        $store = new $class();
        $contextId = $ctx->context()->getId();
        if ($id = $ctx->intArg('reviewAssignmentId')) {
            return ['links' => DB::table('ojsbr_reviewer_links')->where('context_id', $contextId)->where('review_assignment_id', $id)
                ->get(['review_assignment_id', 'user_id', 'created_at', 'expires_at', 'last_used_at', 'uses', 'head_requests'])->map(fn ($r) => (array) $r)->all()];
        }
        return [
            'recentUses' => array_map(fn ($r) => (array) $r, $store->recentUses($contextId, min(200, max(1, $ctx->intArg('limit', 20))))),
            'ignoredScannerRequests' => $store->ignoredHeadRequests($contextId),
        ];
    }
}
