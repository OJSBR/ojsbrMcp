<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/ToolRegistry.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ToolRegistry
 *
 * @brief Every tool of the plugin, by name and by category. A credential enables tools one by
 *  one; the categories only group them on the credential form.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use PKP\plugins\Hook;
use PKP\security\Role;

class ToolRegistry
{
    /** Categories, in the order of the credential form. */
    public const CATEGORIES = ['journal', 'submissions', 'workflow', 'review', 'discussions', 'publication', 'files', 'issues', 'dois', 'users', 'settings', 'payments', 'stats', 'plugins', 'ojsbr'];

    /** Every editorial role (assistants included). */
    public const EDITORS = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT];

    /** Roles that take decisions and assign people. */
    public const DECIDERS = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR];

    /** Journal managers and administrators. */
    public const MANAGERS = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER];

    /** @var array<string, ToolDefinition>|null */
    protected static ?array $tools = null;

    /** @return array<string, ToolDefinition> */
    public static function all(): array
    {
        if (self::$tools === null) {
            $tools = array_merge(
                JournalTools::definitions(),
                SubmissionTools::definitions(),
                WorkflowTools::definitions(),
                ReviewTools::definitions(),
                DiscussionTools::definitions(),
                PublicationTools::definitions(),
                FileTools::definitions(),
                IssueTools::definitions(),
                DoiTools::definitions(),
                UserTools::definitions(),
                PeopleTools::definitions(),
                SettingsTools::definitions(),
                PaymentTools::definitions(),
                StatsTools::definitions(),
                PluginTools::definitions(),
                bridges\BridgeRegistry::definitions(),
            );
            // Other plugins may add tools (ToolDefinition objects) or remove some.
            Hook::call('OjsbrMcp::tools', [&$tools]);
            self::$tools = [];
            foreach ($tools as $tool) {
                if ($tool instanceof ToolDefinition) {
                    self::$tools[$tool->name] = $tool;
                }
            }
        }
        return self::$tools;
    }

    public static function get(string $name): ?ToolDefinition
    {
        return self::all()[$name] ?? null;
    }

    /** @return array<string, ToolDefinition[]> */
    public static function byCategory(): array
    {
        $groups = array_fill_keys(self::CATEGORIES, []);
        foreach (self::all() as $tool) {
            $groups[$tool->category][] = $tool;
        }
        return array_filter($groups);
    }

    /** @return string[] */
    public static function readOnlyNames(): array
    {
        return array_values(array_map(fn (ToolDefinition $t) => $t->name, array_filter(self::all(), fn (ToolDefinition $t) => !$t->write)));
    }

    /** Keep only names of existing tools. */
    public static function filterNames(array $names): array
    {
        return array_values(array_intersect(array_keys(self::all()), array_map('strval', $names)));
    }
}
