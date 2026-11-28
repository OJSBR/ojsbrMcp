<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/Bridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Bridge
 *
 * @brief What the MCP server knows about one OJSBR plugin: its documented settings (for
 *  get_plugin_settings / update_plugin_settings) and the tools that use its data and actions.
 *  The tools exist only in journals where the plugin is installed and on.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use PKP\plugins\Plugin;
use PKP\plugins\PluginRegistry;

abstract class Bridge
{
    /** Folder of the plugin (plugins/<category>/<folder>). */
    abstract public function folder(): string;

    /** Category of the plugin. */
    public function category(): string
    {
        return 'generic';
    }

    /**
     * Settings of the plugin worth documenting: key => [type (bool|int|float|string|object),
     * description]. Keys listed here can be set even before the plugin stored them.
     *
     * @return array<string, array{type: string, description: string}>
     */
    public function settings(): array
    {
        return [];
    }

    /** @return ToolDefinition[] */
    public function tools(): array
    {
        return [];
    }

    /** The plugin object (registered by OJS when it is on). */
    public function plugin(): Plugin
    {
        $plugin = PluginRegistry::getPlugin($this->category(), $this->folder())
            ?? PluginRegistry::loadPlugin($this->category(), $this->folder());
        if (!$plugin) {
            throw ToolError::invalid('plugin_not_installed', "The plugin {$this->folder()} is not installed.");
        }
        return $plugin;
    }

    /** A class of the plugin, loaded through its namespace (the plugin may be lazy-loaded). */
    public function requireClass(string $class): string
    {
        $this->plugin();
        if (!class_exists($class)) {
            throw ToolError::invalid('plugin_version', "The installed version of {$this->folder()} does not provide {$class}; update the plugin.");
        }
        return $class;
    }
}
