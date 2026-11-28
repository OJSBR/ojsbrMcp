<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/Roles.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Roles
 *
 * @brief Role ids as words, both ways.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use PKP\security\Role;

class Roles
{
    public const NAMES = [
        Role::ROLE_ID_SITE_ADMIN => 'site_admin',
        Role::ROLE_ID_MANAGER => 'manager',
        Role::ROLE_ID_SUB_EDITOR => 'section_editor',
        Role::ROLE_ID_ASSISTANT => 'assistant',
        Role::ROLE_ID_AUTHOR => 'author',
        Role::ROLE_ID_REVIEWER => 'reviewer',
        Role::ROLE_ID_READER => 'reader',
        Role::ROLE_ID_SUBSCRIPTION_MANAGER => 'subscription_manager',
    ];

    public static function name(int $roleId): string
    {
        return self::NAMES[$roleId] ?? (string) $roleId;
    }

    /** @return string[] */
    public static function names(array $roleIds): array
    {
        return array_values(array_unique(array_map(fn ($id) => self::name((int) $id), $roleIds)));
    }
}
