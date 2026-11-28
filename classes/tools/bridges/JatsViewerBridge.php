<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/JatsViewerBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class JatsViewerBridge
 *
 * @brief ojsbrJatsViewer: checking that an XML galley is JATS the viewer can show (and in which
 *  languages), and clearing its rendered copy after the XML is replaced.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class JatsViewerBridge extends Bridge
{
    public function folder(): string
    {
        return 'ojsbrJatsViewer';
    }

    public function tools(): array
    {
        return [new ToolDefinition('jats_galley', 'JATS galley',
            'ojsbrJatsViewer: check an XML galley (valid JATS for the viewer, main language and translations found); clearCache=true makes the viewer render it again.',
            'ojsbr', ['properties' => ['submissionId' => ['type' => 'integer'], 'galleyId' => ['type' => 'integer'], 'clearCache' => ['type' => 'boolean']], 'required' => ['submissionId', 'galleyId']],
            ToolRegistry::EDITORS, fn (ToolContext $ctx, array $a) => $this->check($ctx), write: true)];
    }

    public function check(ToolContext $ctx): array
    {
        $doc = $this->requireClass('APP\\plugins\\generic\\ojsbrJatsViewer\\classes\\JatsDocument');
        $submission = $ctx->submission();
        $galley = Repo::galley()->get($ctx->requireInt('galleyId'));
        $publication = $galley ? Repo::publication()->get((int) $galley->getData('publicationId')) : null;
        if (!$galley || !$publication || (int) $publication->getData('submissionId') !== $submission->getId()) {
            throw ToolError::notFound('Galley');
        }
        $file = $galley->getData('submissionFileId') ? Repo::submissionFile()->get((int) $galley->getData('submissionFileId')) : null;
        $info = $file ? app()->get('file')->get((int) $file->getData('fileId')) : null;
        if (!$info) {
            throw ToolError::invalid('no_file', 'The galley has no file.');
        }
        $document = $doc::fromString((string) app()->get('file')->fs->read($info->path));
        $out = ['galleyId' => $galley->getId(), 'mimetype' => $info->mimetype, 'validJats' => $document !== null];
        if ($document) {
            $out['mainLanguage'] = $document->getMainLanguage();
            $out['languages'] = $document->getLanguages();
        }
        if ($ctx->boolArg('clearCache')) {
            if (!$ctx->confirmed()) {
                return $ctx->preview('Clear the rendered copy of the galley so the viewer renders it again.', $out);
            }
            $this->plugin()->getCache()->clear($galley->getId());
            $out['applied'] = true;
        }
        return $out;
    }
}
