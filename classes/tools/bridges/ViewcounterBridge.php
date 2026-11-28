<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ViewcounterBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ViewcounterBridge
 *
 * @brief viewcounter: views and downloads of articles, as the plugin shows them to readers.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class ViewcounterBridge extends Bridge
{
    use SubmissionTitles;

    public function folder(): string
    {
        return 'viewcounter';
    }

    public function settings(): array
    {
        return [
            'showInSummary' => ['type' => 'bool', 'description' => 'Show the counts in tables of contents.'],
            'showInDetails' => ['type' => 'bool', 'description' => 'Show the counts on the article page.'],
        ];
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'article_view_counts',
            'Article views and downloads',
            'viewcounter: abstract views and galley downloads of published articles, the numbers the plugin shows to readers.',
            'ojsbr',
            ['properties' => ['submissionIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => 100]], 'required' => ['submissionIds']],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $args) => $this->counts($ctx),
        )];
    }

    public function counts(ToolContext $ctx): array
    {
        $plugin = $this->plugin();
        $items = [];
        foreach (array_slice($ctx->intList('submissionIds'), 0, 100) as $id) {
            $submission = Repo::submission()->get($id);
            if (!$submission || (int) $submission->getData('contextId') !== $ctx->context()->getId()) {
                $items[] = ['submissionId' => $id, 'error' => 'not found in this journal'];
                continue;
            }
            $items[] = ['submissionId' => $id, 'title' => $this->titleOf($id)] + ($plugin->getCounts($submission) ?? ['views' => null, 'downloads' => null]);
        }
        return ['items' => $items];
    }
}
