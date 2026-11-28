<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/BlindReviewGuardBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BlindReviewGuardBridge
 *
 * @brief blindReviewGuard: checking the review files of a submission for what identifies the
 *  authors (document properties, tracked changes, comments, text, file name), with the
 *  plugin's own scan and the journal's checks, without changing any file; and the findings the
 *  plugin logged when files were sent to review.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\FileTools;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use PKP\submissionFile\SubmissionFile;
use ReflectionMethod;

class BlindReviewGuardBridge extends Bridge
{
    public function folder(): string
    {
        return 'blindReviewGuard';
    }

    public function settings(): array
    {
        $b = fn ($d) => ['type' => 'bool', 'description' => $d];
        return [
            'checkMetadata' => $b('Check document properties (author, company...).'),
            'checkRevisionMarks' => $b('Check tracked changes and comments.'),
            'checkText' => $b('Check the text for author names, emails, ORCID, affiliations.'),
            'checkFilename' => $b('Check the file name.'),
            'autoClean' => $b('Remove identifying metadata from the copy sent to reviewers.'),
            'notify' => $b('Notify the editor of findings.'),
            'scanOpenReview' => $b('Also scan in open review.'),
        ];
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'blind_review_check',
                'Check anonymity of review files',
                'blindReviewGuard: scan the review files of a submission (or one file) for anything that identifies the authors, with the journal\'s checks. Read-only: no file is changed.',
                'ojsbr',
                ['properties' => [
                    'submissionId' => ['type' => 'integer'],
                    'fileId' => ['type' => 'integer', 'description' => 'One file; default every review file of the current round.'],
                ], 'required' => ['submissionId']],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->check($ctx),
            ),
            new ToolDefinition(
                'blind_review_history',
                'Anonymity check history',
                'blindReviewGuard: the findings and cleanings the plugin recorded in the activity log of a submission.',
                'ojsbr',
                ['properties' => ['submissionId' => ['type' => 'integer']], 'required' => ['submissionId']],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->history($ctx),
            ),
        ];
    }

    public function check(ToolContext $ctx): array
    {
        $submission = $ctx->submission();
        $plugin = $this->plugin();
        $files = [];
        if ($fileId = $ctx->intArg('fileId')) {
            $file = Repo::submissionFile()->get($fileId);
            if (!$file || (int) $file->getData('submissionId') !== $submission->getId()) {
                throw ToolError::notFound('File');
            }
            $files[] = $file;
        } else {
            $files = Repo::submissionFile()->getCollector()->filterBySubmissionIds([$submission->getId()])
                ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_REVIEW_FILE, SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE])
                ->getMany()->all();
        }
        if (!$files) {
            throw ToolError::invalid('no_review_files', 'The submission has no review files; pass fileId to check another file.');
        }
        // The plugin's own scan (private), without cleaning: same profile and checks as on upload.
        $scan = new ReflectionMethod($plugin, 'scan');
        $results = [];
        $done = 0;
        foreach ($files as $file) {
            $report = $scan->invoke($plugin, $file, $submission, $ctx->context(), false);
            $results[] = ['file' => FileTools::fileSummary($file), 'report' => $report?->toArray() ?? 'not scanned (no author data or unsupported file)'];
            $ctx->progress(++$done, count($files), 'Scanned ' . $file->getLocalizedData('name'));
        }
        return ['submissionId' => $submission->getId(), 'files' => $results];
    }

    public function history(ToolContext $ctx): array
    {
        $submission = $ctx->submission();
        $items = [];
        foreach (Repo::eventLog()->getCollector()->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION, [$submission->getId()])->getMany() as $entry) {
            $message = (string) $entry->getMessage();
            if (str_contains($message, 'blindReviewGuard') || str_contains((string) $entry->getTranslatedMessage(), 'identif')) {
                $items[] = ['date' => $entry->getDateLogged(), 'file' => $entry->getData('filename'), 'fileId' => $entry->getData('submissionFileId'), 'message' => strip_tags((string) $entry->getTranslatedMessage())];
            }
        }
        return ['submissionId' => $submission->getId(), 'entries' => $items];
    }
}
