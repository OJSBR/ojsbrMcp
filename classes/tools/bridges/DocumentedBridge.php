<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/DocumentedBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DocumentedBridge
 *
 * @brief A bridge with documented settings and no tools (see DocumentedSettings). Not found by
 *  the glob of BridgeRegistry: it is built from the data on demand.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

class DocumentedBridge extends Bridge
{
    public function __construct(protected string $folderName = '', protected string $categoryName = 'generic', protected array $documented = [])
    {
    }

    public function folder(): string
    {
        return $this->folderName;
    }

    public function category(): string
    {
        return $this->categoryName;
    }

    public function settings(): array
    {
        return $this->documented;
    }
}
