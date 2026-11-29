<?php

/**
 * @file plugins/generic/ojsbrMcp/OjsbrMcpPlugin.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OjsbrMcpPlugin
 *
 * @brief A Model Context Protocol (MCP) server inside OJS, so that AI agents (Codex, Claude
 *  Code, Cursor, Gemini CLI...) can do an editor's work through tools, each agent with its own
 *  named credential: the journals and tools it may use, always within what the bound OJS account
 *  may do at that moment, with every call written to an audit log.
 *
 *  - Endpoint: [index.php]/index/api/v1/mcp (every journal of the credential) or
 *    [index.php]/{journal}/api/v1/mcp (that journal), Streamable HTTP transport.
 *  - Management: Settings > MCP (agents), where managers create, view and revoke credentials and
 *    read the audit log of their journal.
 */

namespace APP\plugins\generic\ojsbrMcp;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\McpController;
use APP\plugins\generic\ojsbrMcp\classes\migration\SchemaMigration;
use APP\plugins\generic\ojsbrMcp\classes\pages\McpAccessHandler;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\DB;
use PKP\core\APIRouter;
use PKP\core\PKPRequest;
use PKP\db\DAORegistry;
use PKP\site\VersionDAO;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\RedirectAction;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Role;

class OjsbrMcpPlugin extends GenericPlugin
{
    /** The management page. */
    public const PAGE = 'ojsbrMcp';

    /** Defaults of the site-wide settings. */
    public const DEFAULT_RATE_LIMIT = 120;
    public const DEFAULT_MAX_FILE_MB = 20;

    /**
     * The oldest OJS the plugin is certified on. On an older one it installs and the management
     * page opens, but no credential can be created and every tool call returns ojs_unsupported: tools
     * use core functions that older releases lack (e.g. canEditRepresentations, 3.5.0.6).
     */
    public const MIN_OJS_VERSION = '3.5.0.6';

    /**
     * @param string $category
     * @param string $path
     * @param null|int $mainContextId
     */
    public function register($category, $path, $mainContextId = null): bool
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success || Application::isUnderMaintenance() || !Application::isInstalled()) {
            return $success;
        }

        if ($this->getEnabled($mainContextId)) {
            Hook::add('APIHandler::endpoints::plugin', $this->callbackRegisterApi(...));
            Hook::add('LoadHandler', $this->callbackLoadHandler(...));
            Hook::add('TemplateManager::setupBackendPage', $this->callbackSetupBackendPage(...));
        }
        return $success;
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.ojsbrMcp.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.ojsbrMcp.description');
    }

    public function getInstallMigration(): SchemaMigration
    {
        return new SchemaMigration();
    }

    /**
     * Enabling creates the tables when the folder was copied by hand, and keeps the plugin loaded
     * on site-level requests while any journal uses it: the multi-journal endpoint
     * ([index.php]/index/api/v1/mcp) is a site-level request, where OJS only loads plugins
     * enabled for the site.
     *
     * @param bool $enabled
     */
    public function setEnabled($enabled)
    {
        parent::setEnabled($enabled);
        if ($enabled && !SchemaMigration::installed()) {
            try {
                (new SchemaMigration())->up();
            } catch (\Throwable $e) {
                error_log('ojsbrMcp: could not create the tables of the plugin: ' . $e->getMessage());
            }
        }
        $this->syncSiteEnabled();
    }

    /** The site-level "enabled" flag follows the journals: on while at least one has the plugin on. */
    public function syncSiteEnabled(): void
    {
        $anyJournal = DB::table('plugin_settings')
            ->where('plugin_name', strtolower($this->getName()))
            ->where('setting_name', 'enabled')
            ->where('context_id', '<>', Application::SITE_CONTEXT_ID)
            ->whereIn('setting_value', ['1', 'true'])
            ->exists();
        $this->updateSetting(Application::SITE_CONTEXT_ID, 'enabled', $anyJournal, 'bool');
    }

    /** Ids of the journals where the plugin is enabled. */
    public function enabledContextIds(): array
    {
        return DB::table('plugin_settings')
            ->where('plugin_name', strtolower($this->getName()))
            ->where('setting_name', 'enabled')
            ->where('context_id', '<>', Application::SITE_CONTEXT_ID)
            ->whereIn('setting_value', ['1', 'true'])
            ->pluck('context_id')
            ->map(intval(...))
            ->all();
    }

    /** Tool calls per minute and credential (0: no limit). */
    public function getRateLimit(): int
    {
        $value = $this->getSetting(Application::SITE_CONTEXT_ID, 'rateLimit');
        return $value === null || $value === '' ? self::DEFAULT_RATE_LIMIT : max(0, (int) $value);
    }

    /** Largest file a tool reads or receives. */
    public function getMaxFileBytes(): int
    {
        $value = $this->getSetting(Application::SITE_CONTEXT_ID, 'maxFileMb');
        $mb = $value === null || $value === '' ? self::DEFAULT_MAX_FILE_MB : max(1, (int) $value);
        return $mb * 1048576;
    }

    /**
     * The OJS version installed (e.g. "3.5.0.6"), from the versions table: unlike
     * Application::getCurrentVersion() it also works without a web request (CLI, tests).
     */
    public static function ojsVersion(): string
    {
        static $version = null;
        /** @var VersionDAO $versionDao */
        $versionDao = DAORegistry::getDAO('VersionDAO');
        return $version ??= ($versionDao->getCurrentVersion()?->getVersionString() ?? '0');
    }

    /** Whether a given OJS version is one the plugin is certified on (MIN_OJS_VERSION or newer). */
    public static function supportsOjsVersion(string $version): bool
    {
        return version_compare($version, self::MIN_OJS_VERSION, '>=');
    }

    /** Whether the installed OJS is one the plugin is certified on. */
    public static function ojsSupported(): bool
    {
        return self::supportsOjsVersion(self::ojsVersion());
    }

    /** Section editors (and assistants) of the journal may create credentials for themselves. */
    public function allowsEditorsToCreate(int $contextId): bool
    {
        return (bool) $this->getSetting($contextId, 'allowEditors');
    }

    /**
     * Register the MCP endpoint. A request to a journal's address gets that journal's endpoint;
     * any other, the site-level one.
     *
     * @hook APIHandler::endpoints::plugin [[$apiRouter]]
     */
    public function callbackRegisterApi(string $hookName, APIRouter $router): bool
    {
        if (!SchemaMigration::installed()) {
            return Hook::CONTINUE;
        }
        $request = Application::get()->getRequest();
        $router->registerPluginApiControllers([new McpController($this, $request->getContext() === null)]);
        return Hook::CONTINUE;
    }

    /**
     * @param string $hookName
     * @param array $args [&$page, &$op, &$sourceFile, &$handler]
     */
    public function callbackLoadHandler($hookName, $args): bool
    {
        if ($args[0] !== self::PAGE || !Application::get()->getRequest()->getContext() || !SchemaMigration::installed()) {
            return Hook::CONTINUE;
        }
        $handler = &$args[3];
        $handler = new McpAccessHandler($this);
        return Hook::ABORT;
    }

    /** A menu item in Settings for managers; its own item for editors allowed to create credentials. */
    public function callbackSetupBackendPage($hookName, $args): bool
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || !SchemaMigration::installed() || !McpAccessHandler::canOpen($this, $user, $context->getId())) {
            return Hook::CONTINUE;
        }
        $templateMgr = TemplateManager::getManager($request);
        $menu = $templateMgr->getState('menu');
        if (!is_array($menu) || !$menu) {
            return Hook::CONTINUE;
        }
        $item = [
            'name' => __('plugins.generic.ojsbrMcp.menu'),
            'url' => $this->getPageUrl($request),
            'isCurrent' => $request->getRequestedPage() === self::PAGE,
        ];
        if (isset($menu['settings']['submenu']) && is_array($menu['settings']['submenu'])) {
            $menu['settings']['submenu'][self::PAGE] = $item;
        } else {
            $menu[self::PAGE] = $item + ['icon' => 'Settings'];
        }
        $templateMgr->setState(['menu' => $menu]);
        return Hook::CONTINUE;
    }

    public function getPageUrl(PKPRequest $request, ?string $op = null, array $params = []): string
    {
        return $request->getDispatcher()->url($request, Application::ROUTE_PAGE, null, self::PAGE, $op, null, $params ?: null);
    }

    /** The plugins list links to the management page. */
    public function getActions($request, $actionArgs): array
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled() || !$request->getContext() || !SchemaMigration::installed()) {
            return $actions;
        }
        array_unshift($actions, new LinkAction(
            'ojsbrMcpManage',
            new RedirectAction($this->getPageUrl($request)),
            __('plugins.generic.ojsbrMcp.manage')
        ));
        return $actions;
    }

    /** The roles that open the management page (managers, administrators; editors if allowed). */
    public static function managerRoles(): array
    {
        return [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER];
    }
}

if (!PKP_STRICT_MODE) {
    class_alias('\APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin', '\OjsbrMcpPlugin');
}
