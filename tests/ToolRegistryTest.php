<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/ToolRegistryTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ToolRegistryTest
 *
 * @brief The tools as clients discover them: unique names, valid schemas, honest annotations,
 *  and the confirmation argument on every tool that changes OJS.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\security\Role;
use PKP\tests\PKPTestCase;

#[CoversClass(ToolRegistry::class)]
#[CoversClass(ToolDefinition::class)]
class ToolRegistryTest extends PKPTestCase
{
    public function testNamesAreUniqueAndValid(): void
    {
        $tools = ToolRegistry::all();
        $this->assertGreaterThanOrEqual(100, count($tools));
        foreach ($tools as $name => $tool) {
            $this->assertSame($name, $tool->name);
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,63}$/', $name);
            $this->assertContains($tool->category, ToolRegistry::CATEGORIES, $name);
            $this->assertNotEmpty($tool->roles, $name);
            $this->assertNotEmpty(trim($tool->description), $name);
            $this->assertFalse($tool->destructive && !$tool->write, "{$name} is destructive but not a write tool.");
            // Authors, reviewers and readers never get a tool: the plugin is for editors.
            $this->assertEmpty(array_intersect($tool->roles, [Role::ROLE_ID_AUTHOR, Role::ROLE_ID_REVIEWER, Role::ROLE_ID_READER]), $name);
        }
    }

    public function testEveryToolSerialisesToAValidMcpDefinition(): void
    {
        foreach (ToolRegistry::all() as $tool) {
            foreach ([true, false] as $confirm) {
                $mcp = json_decode(json_encode($tool->toMcp($confirm)), true);
                $this->assertSame('object', $mcp['inputSchema']['type'], $tool->name);
                $this->assertIsArray($mcp['inputSchema']['properties'] ?? [], $tool->name);
                foreach ($mcp['inputSchema']['required'] ?? [] as $required) {
                    $this->assertArrayHasKey($required, $mcp['inputSchema']['properties'], "{$tool->name}: required {$required} is not a property.");
                }
                $this->assertSame(!$tool->write, $mcp['annotations']['readOnlyHint'], $tool->name);
                $this->assertSame($tool->write, array_key_exists('confirm', $mcp['inputSchema']['properties'] ?? []), "{$tool->name}: confirm argument.");
                $this->assertSame($tool->needsJournal, array_key_exists('journal', $mcp['inputSchema']['properties'] ?? []), "{$tool->name}: journal argument.");
            }
        }
    }

    public function testManagerOnlyToolsAreForManagers(): void
    {
        foreach (['invite_user', 'assign_user_roles', 'remove_user_roles', 'set_user_status', 'update_user', 'update_journal_settings', 'create_section', 'update_payment_settings', 'deposit_dois', 'assign_dois', 'mark_dois', 'publish_issue'] as $name) {
            $this->assertSame(ToolRegistry::MANAGERS, ToolRegistry::get($name)->roles, $name);
        }
    }

    public function testReadOnlyPresetHoldsNoWriteTool(): void
    {
        foreach (ToolRegistry::readOnlyNames() as $name) {
            $this->assertFalse(ToolRegistry::get($name)->write, $name);
        }
        $this->assertSame(['list_submissions'], ToolRegistry::filterNames(['list_submissions', 'drop_database', 42]));
    }

    public function testEditorialCoreIsThere(): void
    {
        foreach (['list_submissions', 'get_submission', 'get_submission_workflow', 'record_decision', 'assign_participant', 'assign_reviewer', 'create_discussion', 'publish_publication', 'publish_issue',
            'invite_user', 'update_journal_settings', 'set_publication_fee_status', 'deposit_dois', 'list_payments'] as $name) {
            $this->assertNotNull(ToolRegistry::get($name), $name);
        }
    }
}
