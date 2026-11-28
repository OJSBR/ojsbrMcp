<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ControlledVocabSplitterBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ControlledVocabSplitterBridge
 *
 * @brief controlledVocabSplitter: splitting keywords, subjects, disciplines and agencies pasted
 *  as one line into separate terms, on a version that was saved before the plugin was on.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\PublicationTools;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class ControlledVocabSplitterBridge extends Bridge
{
    public function folder(): string
    {
        return 'controlledVocabSplitter';
    }

    public function settings(): array
    {
        return [
            'fields' => ['type' => 'object', 'description' => 'Fields split: keywords, subjects, disciplines, supportingAgencies.'],
            'separators' => ['type' => 'object', 'description' => 'Separators: semicolon, comma, period.'],
        ];
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'split_keywords',
            'Split pasted keywords',
            'controlledVocabSplitter: split keywords, subjects, disciplines and agencies typed as one line ("a; b; c") into separate terms in a version of a submission, with the journal\'s separators. The preview shows before and after.',
            'ojsbr',
            ['properties' => ['submissionId' => ['type' => 'integer'], 'publicationId' => ['type' => 'integer']], 'required' => ['submissionId']],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $args) => $this->split($ctx),
            write: true,
        )];
    }

    public function split(ToolContext $ctx): array
    {
        $submission = $ctx->submission();
        $publication = PublicationTools::publication($ctx, $submission);
        $plugin = $this->plugin();
        $changes = $plugin->splitStoredVocabs($publication, false);
        if (!$changes) {
            return ['publicationId' => $publication->getId(), 'changes' => [], 'message' => 'Nothing to split.'];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Split the controlled vocabularies of submission {$submission->getId()}.", ['changes' => $changes]);
        }
        return ['applied' => true, 'publicationId' => $publication->getId(), 'changes' => $plugin->splitStoredVocabs($publication, true)];
    }
}
