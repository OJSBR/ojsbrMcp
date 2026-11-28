<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/OrcidManualEntryBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OrcidManualEntryBridge
 *
 * @brief orcidManualEntry: typing the ORCID of a contributor by hand, checked (checksum) and
 *  normalised as the plugin does.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\PublicationTools;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use APP\submission\Submission;

class OrcidManualEntryBridge extends Bridge
{
    public const CLASS_NAME = 'APP\\plugins\\generic\\orcidManualEntry\\OrcidManualEntryPlugin';

    public function folder(): string
    {
        return 'orcidManualEntry';
    }

    public function tools(): array
    {
        return [new ToolDefinition(
            'set_contributor_orcid',
            'Set contributor ORCID',
            'orcidManualEntry: set the ORCID iD of a contributor of an unpublished version (checked with the ORCID checksum and saved as https://orcid.org/...). Not an authenticated ORCID.',
            'ojsbr',
            ['properties' => ['submissionId' => ['type' => 'integer'], 'contributorId' => ['type' => 'integer'], 'orcid' => ['type' => 'string']], 'required' => ['submissionId', 'contributorId', 'orcid']],
            ToolRegistry::EDITORS,
            fn (ToolContext $ctx, array $args) => $this->set($ctx),
            write: true,
        )];
    }

    public function set(ToolContext $ctx): array
    {
        $class = $this->requireClass(self::CLASS_NAME);
        $submission = $ctx->submission();
        $publication = PublicationTools::publication($ctx, $submission);
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::denied('published', 'A published version cannot be changed: create_publication_version first.');
        }
        if (!Repo::submission()->canEditPublication($submission->getId(), $ctx->session->user->getId())) {
            throw ToolError::denied('cannot_edit_publication', 'The account may not edit the contributors of this submission.');
        }
        $author = Repo::author()->get($ctx->requireInt('contributorId'), $publication->getId());
        if (!$author) {
            throw ToolError::notFound('Contributor');
        }
        $orcid = $class::normalizeOrcid($ctx->requireString('orcid'));
        if (!$orcid || !$class::isValidOrcid($orcid)) {
            throw ToolError::invalid('invalid_orcid', 'Not a valid ORCID iD (checksum).');
        }
        $plan = ['contributor' => $author->getFullName(false), 'before' => $author->getData('orcid'), 'after' => $orcid];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Set the ORCID of {$author->getFullName(false)}.", $plan);
        }
        Repo::author()->edit($author, ['orcid' => $orcid]);
        return ['applied' => true] + $plan;
    }
}
