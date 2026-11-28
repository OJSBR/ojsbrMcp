<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/BridgeRegistry.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BridgeRegistry
 *
 * @brief The bridges to OJSBR plugins. Every bridge's tools are registered (so a credential
 *  can enable them); each one runs only where its plugin is installed and on.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use Illuminate\Support\Facades\DB;
use PKP\plugins\PluginRegistry;

class BridgeRegistry
{
    /** @var Bridge[]|null */
    protected static ?array $bridges = null;

    /** @return Bridge[] by folder (lower case) */
    public static function bridges(): array
    {
        if (self::$bridges === null) {
            self::$bridges = [];
            foreach (glob(__DIR__ . '/*Bridge.php') as $file) {
                $class = __NAMESPACE__ . '\\' . basename($file, '.php');
                if (in_array($class, [Bridge::class, DocumentedBridge::class], true) || !class_exists($class)) {
                    continue;
                }
                $bridge = new $class();
                self::$bridges[strtolower($bridge->folder())] = $bridge;
            }
            ksort(self::$bridges);
        }
        return self::$bridges;
    }

    public static function forPlugin(string $folder): ?Bridge
    {
        if ($bridge = self::bridges()[strtolower($folder)] ?? null) {
            return $bridge;
        }
        foreach (DocumentedSettings::all() as $name => $data) {
            if (strtolower($name) === strtolower($folder)) {
                return new DocumentedBridge($name, $data['category'], $data['settings']);
            }
        }
        return null;
    }

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $tools = [];
        foreach (self::bridges() as $bridge) {
            foreach ($bridge->tools() as $tool) {
                $tool->plugin ??= $bridge->folder();
                $tools[] = $tool;
            }
        }
        return $tools;
    }

    /** @return array<string, string[]> plugin folder (lower case) => tool names */
    public static function toolsByPlugin(): array
    {
        $map = [];
        foreach (self::definitions() as $tool) {
            $map[strtolower($tool->plugin)][] = $tool->name;
        }
        return $map;
    }

    /** The plugin is installed and on in the journal (themes and blocks: installed and on). */
    public static function pluginEnabled(string $folder, int $contextId): bool
    {
        static $cache = [];
        $key = strtolower($folder) . ':' . $contextId;
        if (!isset($cache[$key])) {
            $bridge = self::forPlugin($folder);
            $category = $bridge?->category() ?? 'generic';
            $installed = DB::table('versions')->where('product_type', 'plugins.' . $category)->where('product', $folder)->where('current', 1)->exists();
            $plugin = $installed ? (PluginRegistry::getPlugin($category, $folder) ?? PluginRegistry::loadPlugin($category, $folder)) : null;
            $cache[$key] = $plugin !== null && (!method_exists($plugin, 'getEnabled') || $plugin->getEnabled($contextId));
        }
        return $cache[$key];
    }
}
