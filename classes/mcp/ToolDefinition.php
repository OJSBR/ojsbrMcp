<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/mcp/ToolDefinition.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ToolDefinition
 *
 * @brief One MCP tool: its name, schema, category (for the selection on the credential form),
 *  whether it changes anything, the roles that may ever use it, and the code that runs it.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\mcp;

use Closure;

class ToolDefinition
{
    /**
     * @param array $inputSchema JSON Schema of the arguments (type object)
     * @param int[] $roles Roles that may use the tool in a journal (the tool also checks the
     *  submission and stage at each call); used to hide tools the account can never use
     * @param Closure(ToolContext, array): array $handler
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public string $category,
        public array $inputSchema,
        public array $roles,
        public Closure $handler,
        public bool $write = false,
        public bool $destructive = false,
        public bool $needsJournal = true,
        /** Folder of the plugin the tool works with (bridges): the tool exists only where it is on. */
        public ?string $plugin = null,
    ) {
    }

    /** The tool as tools/list describes it. */
    public function toMcp(bool $confirmWrites): array
    {
        $schema = $this->inputSchema;
        $schema['type'] = 'object';
        $schema['properties'] ??= [];
        if ($this->needsJournal) {
            $schema['properties'] = ['journal' => [
                'type' => 'string',
                'description' => 'Journal URL path (as in list_journals). Optional when the credential has a single journal or the endpoint is the journal\'s own.',
            ]] + $schema['properties'];
        }
        $description = $this->description;
        if ($this->write) {
            $schema['properties']['confirm'] = [
                'type' => 'boolean',
                'description' => $confirmWrites
                    ? 'Without confirm=true nothing changes: the call returns a preview of what would be done. Show the preview to the person and call again with confirm=true only after they agree.'
                    : 'Ignored: this credential applies changes on the first call.',
            ];
            if ($confirmWrites) {
                $description .= ' Changes OJS: first call returns a preview; repeat with confirm=true after the person approves.';
            }
        }
        if (empty($schema['properties'])) {
            $schema['properties'] = new \stdClass();
        }

        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => !$this->write,
                'destructiveHint' => $this->write && $this->destructive,
                'idempotentHint' => !$this->write,
                'openWorldHint' => false,
            ],
        ];
    }
}
