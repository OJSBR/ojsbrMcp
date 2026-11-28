<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/SubmissionTitles.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @trait SubmissionTitles
 *
 * @brief The title of a submission, for bridge outputs.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;

trait SubmissionTitles
{
    protected function titleOf(int $submissionId): ?string
    {
        $submission = Repo::submission()->get($submissionId);
        return $submission ? Formatter::localized($submission->getCurrentPublication()?->getData('title'), $submission->getData('locale')) : null;
    }
}
