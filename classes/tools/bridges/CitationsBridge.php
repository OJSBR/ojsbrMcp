<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/CitationsBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CitationsBridge
 *
 * @brief citations: who cites an article, from Crossref Cited-by, Scopus and Europe PMC, with
 *  the plugin's processors and the journal's credentials (which never leave the server).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class CitationsBridge extends Bridge
{
    public const NS = 'APP\\plugins\\generic\\citations\\classes\\processor\\';

    public function folder(): string
    {
        return 'citations';
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'article_citations',
            'Citations of an article',
            'citations: the number of citations and the citing works of an article (by submissionId or DOI), from Crossref Cited-by, Scopus and Europe PMC as configured for the journal.',
            'ojsbr',
            ['properties' => ['submissionId' => ['type' => 'integer'], 'doi' => ['type' => 'string']]],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $args) => $this->citations($ctx),
        )];
    }

    public function citations(ToolContext $ctx): array
    {
        $this->requireClass(self::NS . 'CrossrefProcessor');
        $doi = trim((string) $ctx->arg('doi', ''));
        if ($id = $ctx->intArg('submissionId')) {
            $submission = Repo::submission()->get($id);
            if (!$submission || (int) $submission->getData('contextId') !== $ctx->context()->getId()) {
                throw ToolError::notFound('Submission');
            }
            $doi = (string) $submission->getCurrentPublication()->getDoi();
        }
        if ($doi === '') {
            throw ToolError::invalid('no_doi', 'Give a DOI, or a submission that has one.');
        }
        $settings = json_decode((string) $this->plugin()->getSetting($ctx->context()->getId(), 'settings'), true);
        if (!is_array($settings) || empty($settings['provider'])) {
            throw ToolError::invalid('not_configured', 'The citations plugin is not configured for this journal.');
        }
        $result = [];
        $ctx->progress(0, null, 'Asking the citation services');
        if (in_array($settings['provider'], ['all', 'crossref'], true)) {
            $class = self::NS . 'CrossrefProcessor';
            $result['crossref'] = (new $class())->process($doi, $settings);
        }
        if (in_array($settings['provider'], ['all', 'scopus'], true)) {
            $class = self::NS . 'ScopusProcessor';
            $result['scopus'] = (new $class())->process($doi, $settings);
        }
        if (!empty($settings['showPmc'])) {
            $class = self::NS . 'EuropePmcProcessor';
            $result['europepmc'] = (new $class())->process($doi, $settings);
        }
        return ['doi' => $doi, 'providers' => $result];
    }
}
