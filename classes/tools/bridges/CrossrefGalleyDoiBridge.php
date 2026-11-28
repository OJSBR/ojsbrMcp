<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/CrossrefGalleyDoiBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CrossrefGalleyDoiBridge
 *
 * @brief crossrefGalleyDoi: which galleys of a submission will be deposited with their own DOI
 *  (as components) and which are skipped, by the plugin's own rule.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class CrossrefGalleyDoiBridge extends Bridge
{
    public function folder(): string
    {
        return 'crossrefGalleyDoi';
    }

    public function tools(): array
    {
        return [new ToolDefinition('galley_doi_check', 'Galley DOIs',
            'crossrefGalleyDoi: for each galley of a submission, its DOI and whether it will be deposited as a component (or why not: no DOI, no title).',
            'ojsbr', ['properties' => ['submissionId' => ['type' => 'integer']], 'required' => ['submissionId']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->check($ctx))];
    }

    public function check(ToolContext $ctx): array
    {
        $rule = $this->requireClass('APP\\plugins\\generic\\crossrefGalleyDoi\\classes\\GalleyComponentRule');
        $submission = $ctx->submission();
        $publication = $submission->getCurrentPublication();
        $galleys = [];
        foreach ($publication->getData('galleys') ?? [] as $galley) {
            $galleys[] = ['galleyId' => $galley->getId(), 'label' => $galley->getLabel(), 'locale' => $galley->getLocale(), 'doi' => $galley->getDoi(), 'depositable' => $rule::isDepositable($galley, $publication)];
        }
        return ['submissionId' => $submission->getId(), 'galleys' => $galleys, 'skippedDoiIds' => $rule::skippedDoiIds($submission)];
    }
}
