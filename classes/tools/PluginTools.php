<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/PluginTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PluginTools
 *
 * @brief Any installed plugin, for journal managers: which plugins exist and are on in the
 *  journal, turning them on or off (as the plugins grid), the active theme, and the plugin's
 *  settings of the journal. Secrets (passwords, tokens, keys) are never shown and cannot be
 *  set through MCP. Settings are changed only for keys the plugin already uses, keeping their
 *  type, or for keys a plugin bridge declares (classes/tools/bridges).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\notification\NotificationManager;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\bridges\BridgeRegistry;
use PKP\db\DAORegistry;
use PKP\notification\Notification;
use PKP\plugins\Plugin;
use PKP\plugins\PluginRegistry;
use PKP\plugins\PluginSettingsDAO;
use PKP\plugins\ThemePlugin;

class PluginTools
{
    /** Setting names that hold secrets. */
    public const SECRET_PATTERN = '/(pass(word)?|pwd|secret|token|key|credentials?)$|api_?key|oauth|authorization/i';

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $plugin = ['type' => 'string', 'description' => 'Plugin name as in list_plugins (e.g. ojsbrsearchplugin) or its folder (e.g. ojsbrSearch).'];
        return [
            new ToolDefinition(
                'list_plugins',
                'List plugins',
                'Installed plugins (generic, blocks, themes, import/export, DOI and payment...) with whether each is on in the journal, its version and description, and the MCP tools that work with it.',
                'plugins',
                ['properties' => [
                    'category' => ['type' => 'string', 'description' => 'generic, blocks, themes, importexport, pubIds, reports, paymethod, gateways, oaiMetadataFormats.'],
                    'enabledOnly' => ['type' => 'boolean'],
                    'search' => ['type' => 'string', 'description' => 'Words in the name or description.'],
                ]],
                ToolRegistry::MANAGERS,
                self::listPlugins(...),
            ),
            new ToolDefinition(
                'set_plugin_enabled',
                'Turn plugin on or off',
                'Turn a plugin on or off in the journal, as the plugins list does.',
                'plugins',
                ['properties' => ['plugin' => $plugin, 'enabled' => ['type' => 'boolean']], 'required' => ['plugin', 'enabled']],
                ToolRegistry::MANAGERS,
                self::setEnabled(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'get_plugin_settings',
                'Plugin settings',
                'The settings a plugin keeps for the journal (secrets are hidden), and the settings a plugin bridge documents.',
                'plugins',
                ['properties' => ['plugin' => $plugin], 'required' => ['plugin']],
                ToolRegistry::MANAGERS,
                self::getSettings(...),
            ),
            new ToolDefinition(
                'update_plugin_settings',
                'Change plugin settings',
                'Change settings of a plugin for the journal: keys the plugin already uses (same type) or keys its bridge documents. Secrets cannot be set through MCP.',
                'plugins',
                ['properties' => ['plugin' => $plugin, 'settings' => ['type' => 'object', 'description' => 'setting name => value.']], 'required' => ['plugin', 'settings']],
                ToolRegistry::MANAGERS,
                self::updateSettings(...),
                write: true,
            ),
            new ToolDefinition(
                'set_active_theme',
                'Change theme',
                'Change the theme of the journal (a theme plugin from list_plugins category themes).',
                'plugins',
                ['properties' => ['plugin' => $plugin], 'required' => ['plugin']],
                ToolRegistry::MANAGERS,
                self::setTheme(...),
                write: true,
                destructive: true,
            ),
        ];
    }

    /** @return array<string, Plugin[]> category => plugins by name */
    public static function all(): array
    {
        $out = [];
        foreach (PluginRegistry::getCategories() as $category) {
            $out[$category] = PluginRegistry::loadCategory($category);
        }
        return $out;
    }

    /** A plugin by its name or folder; returns [category, plugin]. */
    public static function find(mixed $name): array
    {
        $name = strtolower(trim((string) $name));
        foreach (self::all() as $category => $plugins) {
            foreach ($plugins as $plugin) {
                if (strtolower($plugin->getName()) === $name || strtolower(basename($plugin->getPluginPath())) === $name) {
                    return [$category, $plugin];
                }
            }
        }
        throw ToolError::notFound('Plugin');
    }

    public static function isSecret(string $key): bool
    {
        return (bool) preg_match(self::SECRET_PATTERN, $key);
    }

    /** A setting with its secrets hidden, also inside arrays and JSON text (e.g. citations keeps credentials in a JSON "settings" key). */
    public static function redact(string $key, mixed $value): mixed
    {
        if (self::isSecret($key)) {
            return $value === '' || $value === null ? '' : '••• (hidden)';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::redact((string) $k, $v);
            }
            return $out;
        }
        if (is_string($value) && ($value[0] ?? '') === '{' && is_array($decoded = json_decode($value, true))) {
            return self::redact($key, $decoded);
        }
        return $value;
    }

    /** A value (array or JSON text) that holds a secret somewhere: such settings are not written through MCP. */
    public static function holdsSecret(mixed $value): bool
    {
        if (is_string($value) && ($value[0] ?? '') === '{') {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $k => $v) {
            if (self::isSecret((string) $k) || self::holdsSecret($v)) {
                return true;
            }
        }
        return false;
    }

    protected static function enabledIn(Plugin $plugin, int $contextId): bool
    {
        if ($plugin instanceof ThemePlugin) {
            return (bool) $plugin->getEnabled($contextId); // null when the theme never saved the setting
        }
        return method_exists($plugin, 'getEnabled') ? (bool) $plugin->getEnabled($contextId) : true;
    }

    public static function listPlugins(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $only = $ctx->arg('category');
        $search = mb_strtolower(trim((string) $ctx->arg('search', '')));
        $toolsByPlugin = BridgeRegistry::toolsByPlugin();
        $items = [];
        foreach (self::all() as $category => $plugins) {
            if ($only && $only !== $category) {
                continue;
            }
            foreach ($plugins as $plugin) {
                $enabled = self::enabledIn($plugin, $context->getId());
                if ($ctx->boolArg('enabledOnly') && !$enabled) {
                    continue;
                }
                $item = array_filter([
                    'plugin' => $plugin->getName(),
                    'folder' => basename($plugin->getPluginPath()),
                    'category' => $category,
                    'displayName' => $plugin->getDisplayName(),
                    'description' => strip_tags((string) $plugin->getDescription()),
                    'enabled' => $enabled,
                    'version' => ($version = $plugin->getCurrentVersion()) ? $version->getVersionString() : null,
                    'activeTheme' => $plugin instanceof ThemePlugin ? $plugin->isActive() : null,
                    'sitePlugin' => $plugin->isSitePlugin() ?: null,
                    'mcpTools' => $toolsByPlugin[strtolower(basename($plugin->getPluginPath()))] ?? null,
                ], fn ($v) => $v !== null && $v !== '');
                if ($search !== '' && !str_contains(mb_strtolower(json_encode($item, JSON_UNESCAPED_UNICODE)), $search)) {
                    continue;
                }
                $items[] = $item;
            }
        }
        return ['journal' => $context->getPath(), 'count' => count($items), 'plugins' => $items];
    }

    public static function setEnabled(ToolContext $ctx, array $args): array
    {
        [$category, $plugin] = self::find($ctx->requireString('plugin'));
        $enabled = $ctx->boolArg('enabled');
        if ($plugin instanceof ThemePlugin) {
            throw ToolError::invalid('use_set_active_theme', 'Themes are chosen with set_active_theme.');
        }
        if (!$enabled && basename($plugin->getPluginPath()) === 'ojsbrMcp') {
            throw ToolError::denied('self', 'The MCP plugin cannot be turned off through MCP.');
        }
        if ($plugin->isSitePlugin()) {
            throw ToolError::denied('site_plugin', 'This is a site-wide plugin: only the site administrator turns it on or off.');
        }
        if (($enabled && !$plugin->getCanEnable()) || (!$enabled && !$plugin->getCanDisable())) {
            throw ToolError::invalid('not_switchable', 'This plugin cannot be turned ' . ($enabled ? 'on' : 'off') . ' from the plugins list.');
        }
        $current = self::enabledIn($plugin, $ctx->context()->getId());
        if ($current === $enabled) {
            throw ToolError::invalid('nothing_to_change', 'The plugin is already ' . ($enabled ? 'on' : 'off') . '.');
        }
        $plan = ['plugin' => $plugin->getName(), 'displayName' => $plugin->getDisplayName(), 'category' => $category, 'enabled' => $enabled];
        if (!$ctx->confirmed()) {
            return $ctx->preview('Turn ' . ($enabled ? 'on' : 'off') . " {$plugin->getDisplayName()} in the journal.", $plan);
        }
        $plugin->setEnabled($enabled);
        (new NotificationManager())->createTrivialNotification(
            $ctx->session->user->getId(),
            $enabled ? Notification::NOTIFICATION_TYPE_PLUGIN_ENABLED : Notification::NOTIFICATION_TYPE_PLUGIN_DISABLED,
            ['pluginName' => $plugin->getDisplayName()]
        );
        return ['applied' => true] + $plan;
    }

    public static function getSettings(ToolContext $ctx, array $args): array
    {
        [$category, $plugin] = self::find($ctx->requireString('plugin'));
        /** @var PluginSettingsDAO $dao */
        $dao = DAORegistry::getDAO('PluginSettingsDAO');
        $settings = [];
        foreach ($dao->getPluginSettings($ctx->context()->getId(), $plugin->getName()) as $key => $value) {
            $settings[$key] = self::redact((string) $key, $value);
        }
        $bridge = BridgeRegistry::forPlugin(basename($plugin->getPluginPath()));
        return array_filter([
            'plugin' => $plugin->getName(),
            'displayName' => $plugin->getDisplayName(),
            'category' => $category,
            'enabled' => self::enabledIn($plugin, $ctx->context()->getId()),
            'settings' => $settings ?: new \stdClass(),
            'documented' => $bridge?->settings() ?: null,
        ], fn ($v) => $v !== null);
    }

    public static function updateSettings(ToolContext $ctx, array $args): array
    {
        [, $plugin] = self::find($ctx->requireString('plugin'));
        $values = $ctx->arg('settings');
        if (!is_array($values) || !$values) {
            throw ToolError::invalid('missing_argument', '"settings" must be an object setting name => value.');
        }
        if ($plugin instanceof \APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin) {
            throw ToolError::denied('self', 'The settings of the MCP plugin are changed on its own page.');
        }
        $contextId = $ctx->context()->getId();
        /** @var PluginSettingsDAO $dao */
        $dao = DAORegistry::getDAO('PluginSettingsDAO');
        $current = $dao->getPluginSettings($contextId, $plugin->getName());
        $documented = BridgeRegistry::forPlugin(basename($plugin->getPluginPath()))?->settings() ?? [];
        $changes = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if ($key === 'enabled') {
                throw ToolError::invalid('use_set_plugin_enabled', 'Use set_plugin_enabled to turn the plugin on or off.');
            }
            if (self::isSecret($key)) {
                throw ToolError::denied('secret_setting', "\"{$key}\" holds a secret: set it on the plugin's settings form.");
            }
            if (self::holdsSecret($current[$key] ?? null) || self::holdsSecret($value)) {
                throw ToolError::denied('secret_setting', "\"{$key}\" contains secrets: change it on the plugin's settings form or with the plugin's own MCP tool.");
            }
            if (!array_key_exists($key, $current) && !isset($documented[$key])) {
                throw ToolError::invalid('unknown_setting', "The plugin has no setting \"{$key}\" in this journal (get_plugin_settings lists them).");
            }
            $type = $documented[$key]['type'] ?? self::typeOf($current[$key] ?? $value);
            $changes[$key] = ['before' => $current[$key] ?? null, 'after' => self::cast($value, $type, $key), 'type' => $type];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change settings of {$plugin->getDisplayName()}: " . implode(', ', array_keys($changes)) . '.', ['changes' => $changes]);
        }
        foreach ($changes as $key => $change) {
            $plugin->updateSetting($contextId, $key, $change['after'], $change['type'] === 'array' ? 'object' : $change['type']);
        }
        return ['applied' => true, 'plugin' => $plugin->getName(), 'changed' => array_keys($changes)];
    }

    protected static function typeOf(mixed $value): string
    {
        return match (true) {
            is_bool($value) => 'bool',
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_array($value) => 'object',
            default => 'string',
        };
    }

    protected static function cast(mixed $value, string $type, string $key): mixed
    {
        return match ($type) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => is_numeric($value) ? (int) $value : throw ToolError::invalid('invalid_argument', "\"{$key}\" must be an integer."),
            'float' => is_numeric($value) ? (float) $value : throw ToolError::invalid('invalid_argument', "\"{$key}\" must be a number."),
            'object', 'array' => is_array($value) ? $value : throw ToolError::invalid('invalid_argument', "\"{$key}\" must be an object or list."),
            default => is_scalar($value) || $value === null ? (string) $value : throw ToolError::invalid('invalid_argument', "\"{$key}\" must be text."),
        };
    }

    public static function setTheme(ToolContext $ctx, array $args): array
    {
        [$category, $plugin] = self::find($ctx->requireString('plugin'));
        if (!$plugin instanceof ThemePlugin) {
            throw ToolError::invalid('not_a_theme', 'This plugin is not a theme.');
        }
        $context = $ctx->context();
        $path = basename($plugin->getPluginPath());
        $plan = ['before' => $context->getData('themePluginPath'), 'after' => $path, 'displayName' => $plugin->getDisplayName()];
        if ($plan['before'] === $path) {
            throw ToolError::invalid('nothing_to_change', 'This theme is already active.');
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change the theme of the journal to {$plugin->getDisplayName()}.", $plan);
        }
        if (!$plugin->getEnabled($context->getId())) {
            $plugin->setEnabled(true);
        }
        app()->get('context')->edit($context, ['themePluginPath' => $path], Application::get()->getRequest());
        return ['applied' => true] + $plan;
    }
}
