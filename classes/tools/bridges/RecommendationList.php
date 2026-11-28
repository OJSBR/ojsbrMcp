<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/RecommendationList.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @trait RecommendationList
 *
 * @brief Shared code of the recommendByAuthor and recommendBySimilarity bridges.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;

trait RecommendationList
{
    protected function publishedOf(ToolContext $ctx): \APP\submission\Submission
    {
        $id = $ctx->requireInt('submissionId');
        $ctx->submissionId = $id;
        $submission = Repo::submission()->get($id);
        if (!$submission || (int) $submission->getData('contextId') !== $ctx->context()->getId()) {
            throw ToolError::notFound('Submission');
        }
        return $submission;
    }

    /** @param int[] $ids */
    protected function describe(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $submission = Repo::submission()->get((int) $id);
            if ($submission) {
                $publication = $submission->getCurrentPublication();
                $out[] = [
                    'submissionId' => $submission->getId(),
                    'title' => Formatter::localized($publication->getData('title'), $submission->getData('locale')),
                    'authors' => implode('; ', array_map(fn ($a) => $a->getFullName(false), iterator_to_array($publication->getData('authors') ?? []))),
                    'datePublished' => $publication->getData('datePublished'),
                ];
            }
        }
        return $out;
    }
}
