<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/pages/McpAccessHandler.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class McpAccessHandler
 *
 * @brief The management page: credentials, the audit log, how to connect a client, and the
 *  settings. What each person sees and changes follows their administrative scope:
 *  - site administrators: every credential and every audit entry;
 *  - journal managers: the credentials that include their journal (they can take their journal
 *    out of any of them, and revoke those whose journals they all manage) and the audit log of
 *    their journal;
 *  - section editors and assistants, when the journal allows: their own credentials and audit.
 *  A credential always acts as the person who created it, in journals where that person has an
 *  editorial role.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\pages;

use APP\core\Application;
use APP\handler\Handler;
use APP\plugins\generic\ojsbrMcp\classes\mcp\McpController;
use APP\plugins\generic\ojsbrMcp\classes\security\AgentSession;
use APP\plugins\generic\ojsbrMcp\classes\security\AuditLog;
use APP\plugins\generic\ojsbrMcp\classes\security\Credential;
use APP\plugins\generic\ojsbrMcp\classes\security\CredentialRepository;
use APP\plugins\generic\ojsbrMcp\classes\tools\Roles;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin;
use APP\template\TemplateManager;
use APP\facades\Repo;
use PKP\context\Context;
use PKP\core\PKPApplication;
use PKP\core\PKPRequest;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\Role;
use PKP\user\User;

class McpAccessHandler extends Handler
{
    /** @copydoc PKPHandler::_isBackendPage */
    public $_isBackendPage = true;

    public const AUDIT_PAGE_SIZE = 50;

    protected CredentialRepository $credentials;
    protected AuditLog $audit;

    public function __construct(protected OjsbrMcpPlugin $plugin)
    {
        parent::__construct();
        $this->credentials = new CredentialRepository();
        $this->audit = new AuditLog();
        $this->addRoleAssignment(
            [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT],
            ['index', 'create', 'revoke', 'removeJournal', 'saveSettings']
        );
    }

    /**
     * @param PKPRequest $request
     * @param array $args
     * @param array $roleAssignments
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        if (!parent::authorize($request, $args, $roleAssignments)) {
            return false;
        }
        return self::canOpen($this->plugin, $request->getUser(), $request->getContext()->getId());
    }

    /** Managers and administrators always; section editors and assistants when the journal allows. */
    public static function canOpen(OjsbrMcpPlugin $plugin, User $user, int $contextId): bool
    {
        $roles = AgentSession::userRolesIn($user->getId(), $contextId);
        if ($user->hasRole([Role::ROLE_ID_SITE_ADMIN], PKPApplication::SITE_CONTEXT_ID) || in_array(Role::ROLE_ID_MANAGER, $roles, true)) {
            return true;
        }
        return $plugin->allowsEditorsToCreate($contextId) && (bool) array_intersect([Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT], $roles);
    }

    protected function isSiteAdmin(User $user): bool
    {
        return $user->hasRole([Role::ROLE_ID_SITE_ADMIN], PKPApplication::SITE_CONTEXT_ID);
    }

    protected function isManager(User $user, int $contextId): bool
    {
        return in_array(Role::ROLE_ID_MANAGER, AgentSession::userRolesIn($user->getId(), $contextId), true);
    }

    /**
     * Journals the user may put in a new credential: plugin enabled and an editorial role there
     * (managers and administrators; editors only where the journal allows them).
     *
     * @return array<int, Context>
     */
    protected function creatableContexts(User $user): array
    {
        $contexts = [];
        $admin = $this->isSiteAdmin($user);
        foreach ($this->plugin->enabledContextIds() as $contextId) {
            $context = Application::getContextDAO()->getById($contextId);
            if (!$context) {
                continue;
            }
            $roles = AgentSession::userRolesIn($user->getId(), $contextId);
            if ($admin || in_array(Role::ROLE_ID_MANAGER, $roles, true)
                || ($this->plugin->allowsEditorsToCreate($contextId) && array_intersect([Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT], $roles))) {
                $contexts[$contextId] = $context;
            }
        }
        return $contexts;
    }

    /** Journals whose credentials and audit the user oversees (managers: where they manage). */
    protected function managedContextIds(User $user): ?array
    {
        if ($this->isSiteAdmin($user)) {
            return null;
        }
        return array_values(array_filter($this->plugin->enabledContextIds(), fn ($id) => $this->isManager($user, $id)));
    }

    /** What the user may do with a credential: revoke it, or only take the current journal out of it. */
    protected function permissions(Credential $credential, User $user, int $contextId): array
    {
        $own = $credential->userId === $user->getId() || $credential->createdBy === $user->getId();
        if ($this->isSiteAdmin($user)) {
            return ['view' => true, 'revoke' => true, 'removeJournal' => $credential->allowsContext($contextId) && count($credential->contextIds) > 1];
        }
        $managed = $this->managedContextIds($user) ?? [];
        $managesAll = $credential->contextIds && !array_diff($credential->contextIds, $managed);
        $managesHere = in_array($contextId, $managed, true) && $credential->allowsContext($contextId);
        return [
            'view' => $own || $managesHere,
            'revoke' => $own || $managesAll,
            'removeJournal' => $managesHere && count($credential->contextIds) > 1,
        ];
    }

    /** Why credentials cannot be created on this OJS (older than the certified one), or null. */
    public static function unsupportedMessage(): ?string
    {
        if (OjsbrMcpPlugin::ojsSupported()) {
            return null;
        }
        return __('plugins.generic.ojsbrMcp.ojsUnsupported', ['current' => OjsbrMcpPlugin::ojsVersion(), 'required' => OjsbrMcpPlugin::MIN_OJS_VERSION]);
    }

    /** A translation, or the given text for tools added by other plugins (no locale key). */
    protected static function text(string $key, string $fallback): string
    {
        $text = __($key);
        return str_starts_with($text, '##') ? $fallback : $text;
    }

    /**
     * @param array $args
     * @param PKPRequest $request
     */
    public function index($args, $request, array $extra = [])
    {
        $this->setupTemplate($request);
        $context = $request->getContext();
        $user = $request->getUser();
        $templateMgr = TemplateManager::getManager($request);

        $admin = $this->isSiteAdmin($user);
        $manager = $admin || $this->isManager($user, $context->getId());
        $credentials = $manager
            ? $this->credentials->getMany($admin ? null : [$context->getId()], $user->getId())
            : array_filter($this->credentials->getMany([], $user->getId()), fn (Credential $c) => $c->userId === $user->getId());

        $contextNames = [];
        foreach (Application::getContextDAO()->getAll()->toArray() as $c) {
            $contextNames[$c->getId()] = $c->getLocalizedName();
        }
        $userNames = [];
        $name = function (?int $id) use (&$userNames) {
            if (!$id) {
                return '';
            }
            return $userNames[$id] ??= (Repo::user()->get($id, true)?->getFullName() ?? "#{$id}");
        };

        $rows = [];
        $visibleIds = [];
        foreach ($credentials as $credential) {
            $permissions = $this->permissions($credential, $user, $context->getId());
            if (!$permissions['view']) {
                continue;
            }
            $visibleIds[] = $credential->id;
            $rows[] = [
                'credential' => $credential,
                'status' => $credential->getStatus(),
                'account' => $name($credential->userId),
                'createdBy' => $name($credential->createdBy),
                'revokedBy' => $name($credential->revokedBy),
                'journals' => array_map(fn ($id) => $contextNames[$id] ?? "#{$id}", $credential->contextIds),
                'toolCount' => count(ToolRegistry::filterNames($credential->tools)),
                'writeCount' => count(array_diff(ToolRegistry::filterNames($credential->tools), ToolRegistry::readOnlyNames())),
                'permissions' => $permissions,
            ];
        }

        // Audit: administrators everything; managers their journal (and the credentials they see);
        // others only their own credentials.
        $filters = [
            'credentialId' => (string) $request->getUserVar('auditCredential'),
            'result' => (string) $request->getUserVar('auditResult'),
            'tool' => (string) $request->getUserVar('auditTool'),
            'dateFrom' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->getUserVar('auditFrom')) ? (string) $request->getUserVar('auditFrom') : '',
            'dateTo' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->getUserVar('auditTo')) ? (string) $request->getUserVar('auditTo') : '',
        ];
        $auditPage = max(1, (int) $request->getUserVar('auditPage'));
        if ($admin) {
            $audit = $this->audit->getMany(null, [], $filters, ($auditPage - 1) * self::AUDIT_PAGE_SIZE, self::AUDIT_PAGE_SIZE);
        } elseif ($manager) {
            $audit = $this->audit->getMany([$context->getId()], $visibleIds, $filters, ($auditPage - 1) * self::AUDIT_PAGE_SIZE, self::AUDIT_PAGE_SIZE);
        } else {
            $own = $visibleIds ?: [0];
            if ($filters['credentialId'] !== '' && !in_array((int) $filters['credentialId'], $own, true)) {
                $filters['credentialId'] = '0';
            }
            $audit = $this->audit->getMany(null, [], $filters + ['credentialIds' => $own], ($auditPage - 1) * self::AUDIT_PAGE_SIZE, self::AUDIT_PAGE_SIZE);
        }
        $auditRows = [];
        foreach ($audit['items'] as $entry) {
            $details = $entry->details ? json_decode($entry->details, true) : null;
            $auditRows[] = [
                'entry' => $entry,
                'journal' => $entry->context_id ? ($contextNames[(int) $entry->context_id] ?? '#' . $entry->context_id) : '',
                'account' => $name($entry->user_id !== null ? (int) $entry->user_id : null),
                'actor' => $name($entry->actor_id !== null ? (int) $entry->actor_id : null),
                'details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
            ];
        }

        $toolGroups = [];
        foreach (ToolRegistry::byCategory() as $category => $tools) {
            $toolGroups[$category] = array_map(fn ($t) => [
                'name' => $t->name,
                'title' => self::text("plugins.generic.ojsbrMcp.tool.{$t->name}", $t->title),
                'description' => self::text("plugins.generic.ojsbrMcp.tool.{$t->name}.description", $t->description),
                'write' => $t->write,
                'destructive' => $t->destructive,
                'plugin' => $t->plugin,
                'pluginActive' => $t->plugin === null || \APP\plugins\generic\ojsbrMcp\classes\tools\bridges\BridgeRegistry::pluginEnabled($t->plugin, $context->getId()),
            ], $tools);
        }

        $dispatcher = $request->getDispatcher();
        $templateMgr->assign($extra + [
            'pageTitle' => __('plugins.generic.ojsbrMcp.pageTitle'),
            'tab' => $extra['tab'] ?? ((string) $request->getUserVar('tab') ?: 'credentials'),
            'rows' => $rows,
            'auditRows' => $auditRows,
            'auditTotal' => $audit['total'],
            'auditPage' => $auditPage,
            'auditPages' => max(1, (int) ceil($audit['total'] / self::AUDIT_PAGE_SIZE)),
            'auditFilters' => $filters,
            'auditCredentials' => array_map(fn ($r) => ['id' => $r['credential']->id, 'name' => $r['credential']->name], $rows),
            'toolGroups' => $toolGroups,
            'readOnlyTools' => ToolRegistry::readOnlyNames(),
            'creatableContexts' => array_map(fn (Context $c) => ['id' => $c->getId(), 'name' => $c->getLocalizedName(), 'path' => $c->getPath()], $this->creatableContexts($user)),
            'mcpContextId' => $context->getId(),
            'mcpAccount' => $user->getFullName() . ' (' . $user->getUsername() . ')',
            'mcpRoles' => Roles::names(AgentSession::userRolesIn($user->getId(), $context->getId())),
            'isSiteAdmin' => $admin,
            'isManager' => $manager,
            'siteEndpoint' => $dispatcher->url($request, PKPApplication::ROUTE_API, Application::SITE_CONTEXT_PATH, McpController::HANDLER_PATH),
            'journalEndpoint' => $dispatcher->url($request, PKPApplication::ROUTE_API, $context->getPath(), McpController::HANDLER_PATH),
            'settings' => [
                'allowEditors' => $this->plugin->allowsEditorsToCreate($context->getId()),
                'rateLimit' => $this->plugin->getRateLimit(),
                'maxFileMb' => (int) round($this->plugin->getMaxFileBytes() / 1048576),
            ],
            'pageUrl' => $this->plugin->getPageUrl($request),
            'csrfToken' => $request->getSession()->token(),
            'ojsUnsupported' => self::unsupportedMessage(),
        ]);

        $assetsUrl = $request->getBaseUrl() . '/' . $this->plugin->getPluginPath();
        $version = fn (string $file) => is_file($path = $this->plugin->getPluginPath() . '/' . $file) ? (string) filemtime($path) : '';
        $templateMgr->addStyleSheet('ojsbrMcp', $assetsUrl . '/css/ojsbrMcp.css?v=' . $version('css/ojsbrMcp.css'), ['contexts' => 'backend']);
        $templateMgr->addJavaScript('ojsbrMcp', $assetsUrl . '/js/ojsbrMcp.js?v=' . $version('js/ojsbrMcp.js'), ['contexts' => 'backend', 'priority' => TemplateManager::STYLE_SEQUENCE_LAST]);
        $templateMgr->display($this->plugin->getTemplateResource('manage.tpl'));
    }

    /**
     * Create a credential. The token is shown in this response only (never in an address).
     *
     * @param array $args
     * @param PKPRequest $request
     */
    public function create($args, $request)
    {
        if (!$request->isPost() || !$request->checkCSRF()) {
            return $this->index($args, $request, ['tab' => 'create', 'error' => __('form.csrfInvalid')]);
        }
        if (($unsupported = self::unsupportedMessage()) !== null) {
            return $this->index($args, $request, ['tab' => 'create', 'error' => $unsupported]);
        }
        $user = $request->getUser();
        $allowed = $this->creatableContexts($user);
        $name = trim((string) $request->getUserVar('name'));
        $contextIds = array_values(array_intersect(array_map(intval(...), (array) $request->getUserVar('contextIds')), array_keys($allowed)));
        $tools = ToolRegistry::filterNames((array) $request->getUserVar('tools'));
        $expires = trim((string) $request->getUserVar('expiresAt'));
        $confirmWrites = (bool) $request->getUserVar('confirmWrites');

        $errors = [];
        if ($name === '') {
            $errors[] = __('plugins.generic.ojsbrMcp.error.name');
        }
        if (!$contextIds) {
            $errors[] = __('plugins.generic.ojsbrMcp.error.journals');
        }
        if (!$tools) {
            $errors[] = __('plugins.generic.ojsbrMcp.error.tools');
        }
        if ($expires !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires) || strtotime($expires) <= time())) {
            $errors[] = __('plugins.generic.ojsbrMcp.error.expires');
        }
        if ($errors) {
            return $this->index($args, $request, ['tab' => 'create', 'error' => implode(' ', $errors), 'form' => compact('name', 'contextIds', 'tools', 'expires', 'confirmWrites')]);
        }

        [$credential, $token] = $this->credentials->create($user->getId(), $name, $contextIds, $tools, $confirmWrites, $expires !== '' ? $expires . ' 23:59:59' : null, $user->getId());
        $this->audit->log([
            'event' => AuditLog::EVENT_CREATE,
            'result' => AuditLog::RESULT_SUCCESS,
            'credentialId' => $credential->id,
            'userId' => $credential->userId,
            'actorId' => $user->getId(),
            'contextId' => $request->getContext()->getId(),
            'message' => 'Credential "' . $credential->name . '" created for journals ' . implode(',', $contextIds) . ' with ' . count($tools) . ' tools.',
            'ip' => $request->getRemoteAddr(),
            'userAgent' => $request->getUserAgent(),
        ]);
        header('Cache-Control: no-store');
        return $this->index($args, $request, ['tab' => 'credentials', 'newToken' => $token, 'newCredential' => $credential]);
    }

    /**
     * @param array $args
     * @param PKPRequest $request
     */
    public function revoke($args, $request)
    {
        return $this->changeCredential($request, $args, 'revoke');
    }

    /**
     * @param array $args
     * @param PKPRequest $request
     */
    public function removeJournal($args, $request)
    {
        return $this->changeCredential($request, $args, 'removeJournal');
    }

    protected function changeCredential(PKPRequest $request, array $args, string $action)
    {
        if (!$request->isPost() || !$request->checkCSRF()) {
            return $this->index($args, $request, ['error' => __('form.csrfInvalid')]);
        }
        $user = $request->getUser();
        $context = $request->getContext();
        $credential = $this->credentials->get((int) $request->getUserVar('credentialId'));
        if (!$credential || !$this->permissions($credential, $user, $context->getId())[$action]) {
            return $this->index($args, $request, ['error' => __('plugins.generic.ojsbrMcp.error.notAllowed')]);
        }
        if ($action === 'revoke') {
            $done = $this->credentials->revoke($credential->id, $user->getId());
            $event = AuditLog::EVENT_REVOKE;
            $message = __('plugins.generic.ojsbrMcp.revoked', ['name' => $credential->name]);
        } else {
            $done = $this->credentials->removeContext($credential->id, $context->getId());
            $event = AuditLog::EVENT_JOURNAL_REMOVED;
            $message = __('plugins.generic.ojsbrMcp.journalRemoved', ['name' => $credential->name]);
        }
        if ($done) {
            $this->audit->log([
                'event' => $event,
                'result' => AuditLog::RESULT_SUCCESS,
                'credentialId' => $credential->id,
                'userId' => $credential->userId,
                'actorId' => $user->getId(),
                'contextId' => $context->getId(),
                'ip' => $request->getRemoteAddr(),
                'userAgent' => $request->getUserAgent(),
            ]);
        }
        return $this->index($args, $request, ['notice' => $message]);
    }

    /**
     * Journal setting (managers): editors may create credentials. Site settings (administrators):
     * rate limit and file size.
     *
     * @param array $args
     * @param PKPRequest $request
     */
    public function saveSettings($args, $request)
    {
        if (!$request->isPost() || !$request->checkCSRF()) {
            return $this->index($args, $request, ['tab' => 'settings', 'error' => __('form.csrfInvalid')]);
        }
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$this->isSiteAdmin($user) && !$this->isManager($user, $context->getId())) {
            return $this->index($args, $request, ['tab' => 'settings', 'error' => __('plugins.generic.ojsbrMcp.error.notAllowed')]);
        }
        $this->plugin->updateSetting($context->getId(), 'allowEditors', (bool) $request->getUserVar('allowEditors'), 'bool');
        if ($this->isSiteAdmin($user)) {
            $this->plugin->updateSetting(Application::SITE_CONTEXT_ID, 'rateLimit', max(0, (int) $request->getUserVar('rateLimit')), 'int');
            $this->plugin->updateSetting(Application::SITE_CONTEXT_ID, 'maxFileMb', min(512, max(1, (int) $request->getUserVar('maxFileMb'))), 'int');
        }
        return $this->index($args, $request, ['tab' => 'settings', 'notice' => __('plugins.generic.ojsbrMcp.settingsSaved')]);
    }
}
