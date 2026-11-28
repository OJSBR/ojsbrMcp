<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/StageMailer.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class StageMailer
 *
 * @brief The discussion email of a workflow stage, as the discussion grid picks it.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\submission\Submission;
use PKP\context\Context;
use PKP\controllers\grid\queries\traits\StageMailable;
use PKP\mail\Mailable;

class StageMailer
{
    use StageMailable;

    public function __construct(protected int $stageId)
    {
    }

    public function getStageId()
    {
        return $this->stageId;
    }

    public function mailable(Context $context, Submission $submission): Mailable
    {
        return $this->getStageMailable($context, $submission);
    }
}
