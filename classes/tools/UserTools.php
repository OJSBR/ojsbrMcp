<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/UserTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UserTools
 *
 * @brief Finding people of the journal to assign (editors, copyeditors, layout editors...).
 *  Only users with a role in the journal of the call are returned.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use PKP\userGroup\UserGroup;

class UserTools
{
    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                'search_users',
                'Search journal users',
                'People with a role in the journal, by name, email or user group, with their user groups (to pick userId and userGroupId for assign_participant).',
                'users',
                ['properties' => [
                    'search' => ['type' => 'string', 'description' => 'Name, email, username or affiliation.'],
                    'userGroupIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'roles' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Roles::NAMES)]],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ]],
                ToolRegistry::DECIDERS,
                self::searchUsers(...),
            ),
        ];
    }

    public static function searchUsers(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $collector = Repo::user()->getCollector()->filterByContextIds([$context->getId()]);
        if (($search = trim((string) $ctx->arg('search', ''))) !== '') {
            $collector->searchPhrase(mb_substr($search, 0, 100));
        }
        if ($groups = $ctx->intList('userGroupIds')) {
            $collector->filterByUserGroupIds($groups);
        }
        $roleIds = [];
        foreach ((array) $ctx->arg('roles', []) as $role) {
            $id = array_search($role, Roles::NAMES, true);
            if ($id !== false) {
                $roleIds[] = (int) $id;
            }
        }
        if ($roleIds) {
            $collector->filterByRoleIds($roleIds);
        }
        $total = $collector->getCount();
        $count = min(100, max(1, $ctx->intArg('count', 20)));
        $names = [];
        foreach (UserGroup::withContextIds([$context->getId()])->get() as $group) {
            $names[$group->id] = ['userGroupId' => $group->id, 'name' => $group->getLocalizedData('name'), 'role' => Roles::name((int) $group->roleId)];
        }
        $items = [];
        foreach ($collector->limit($count)->offset(max(0, $ctx->intArg('offset', 0)))->getMany() as $user) {
            $groupIds = UserGroup::withContextIds([$context->getId()])->withUserIds([$user->getId()])->pluck('user_group_id')->all();
            $items[] = Formatter::user($user) + ['userGroups' => array_values(array_filter(array_map(fn ($id) => $names[$id] ?? null, $groupIds)))];
        }
        return ['itemsMax' => $total, 'items' => $items];
    }
}
