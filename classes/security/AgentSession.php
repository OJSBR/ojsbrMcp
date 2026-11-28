<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/security/AgentSession.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AgentSession
 *
 * @brief What one request may do: the intersection of the credential (journals and tools) with
 *  what the bound account may do in OJS *now*. Roles, the account's state and submission access
 *  are read again at every request, so a disabled account, a lost role or a removed assignment
 *  apply on the very next call, while the token stays the same.
 *
 *  Submission access is OJS's own: Repo::user()->getAccessibleWorkflowStages(), the function the
 *  core policies (SubmissionAccessPolicy, WorkflowStageAccessPolicy) are built on.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\security;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\db\DAORegistry;
use PKP\security\Role;
use PKP\security\RoleDAO;
use PKP\user\User;

class AgentSession
{
    /** Roles that work on submissions as editors: only they can use the plugin. */
    public const EDITORIAL_ROLES = [
        Role::ROLE_ID_SITE_ADMIN,
        Role::ROLE_ID_MANAGER,
        Role::ROLE_ID_SUB_EDITOR,
        Role::ROLE_ID_ASSISTANT,
    ];

    /** @var array<int, int[]> */
    protected array $roles = [];

    /** @var array<int, Context>|null */
    protected ?array $contexts = null;

    protected ?bool $isSiteAdmin = null;

    public function __construct(
        public readonly Credential $credential,
        public readonly User $user,
        protected OjsbrMcpPlugin $plugin,
        /** The journal of the endpoint address, when the agent connected to a journal's own endpoint. */
        public readonly ?Context $endpointContext = null,
    ) {
    }

    public function isSiteAdmin(): bool
    {
        if ($this->isSiteAdmin === null) {
            /** @var RoleDAO $roleDao */
            $roleDao = DAORegistry::getDAO('RoleDAO');
            $this->isSiteAdmin = $roleDao->userHasRole(Application::SITE_CONTEXT_ID, $this->user->getId(), Role::ROLE_ID_SITE_ADMIN);
        }
        return $this->isSiteAdmin;
    }

    /**
     * The account's roles in a journal now (site administrators also get ROLE_ID_SITE_ADMIN).
     *
     * @return int[]
     */
    public function rolesIn(int $contextId): array
    {
        if (!isset($this->roles[$contextId])) {
            $this->roles[$contextId] = self::userRolesIn($this->user->getId(), $contextId);
            if ($this->isSiteAdmin()) {
                $this->roles[$contextId][] = Role::ROLE_ID_SITE_ADMIN;
            }
            $this->roles[$contextId] = array_values(array_unique($this->roles[$contextId]));
        }
        return $this->roles[$contextId];
    }

    /** @return int[] */
    public static function userRolesIn(int $userId, int $contextId): array
    {
        /** @var RoleDAO $roleDao */
        $roleDao = DAORegistry::getDAO('RoleDAO');
        return array_map(fn (Role $role) => (int) $role->getRoleId(), $roleDao->getByUserId($userId, $contextId));
    }

    public function hasAnyRole(int $contextId, array $roleIds): bool
    {
        return (bool) array_intersect($roleIds, $this->rolesIn($contextId));
    }

    /** Managers and administrators see every submission of the journal; others only assigned ones. */
    public function canAccessUnassigned(int $contextId): bool
    {
        return $this->hasAnyRole($contextId, [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER]);
    }

    /**
     * The journals this request may use: those of the credential where the plugin is enabled and
     * the account has an editorial role now.
     *
     * @return array<int, Context> by id
     */
    public function contexts(): array
    {
        if ($this->contexts === null) {
            $this->contexts = [];
            $contextDao = Application::getContextDAO();
            foreach ($this->credential->contextIds as $contextId) {
                $context = $contextDao->getById($contextId);
                if ($context
                    && $this->plugin->getEnabled($contextId)
                    && $this->hasAnyRole($contextId, self::EDITORIAL_ROLES)
                    && (!$this->endpointContext || $this->endpointContext->getId() === $contextId)) {
                    $this->contexts[$contextId] = $context;
                }
            }
        }
        return $this->contexts;
    }

    /**
     * The journal a tool call is about, by URL path or id. Without one: the endpoint's journal, or
     * the only journal of the credential.
     */
    public function resolveContext(mixed $journal): Context
    {
        $contexts = $this->contexts();
        if ($journal === null || $journal === '') {
            if ($this->endpointContext && isset($contexts[$this->endpointContext->getId()])) {
                return $contexts[$this->endpointContext->getId()];
            }
            if (count($contexts) === 1) {
                return reset($contexts);
            }
            throw ToolError::invalid('journal_required', $contexts
                ? 'This credential can use several journals: pass "journal" with one of: ' . implode(', ', array_map(fn (Context $c) => $c->getPath(), $contexts)) . '.'
                : 'This credential cannot use any journal now (journals removed, plugin disabled or editorial role lost).');
        }
        foreach ($contexts as $context) {
            if ($context->getPath() === (string) $journal || (is_numeric($journal) && $context->getId() === (int) $journal)) {
                return $context;
            }
        }
        throw ToolError::denied('journal_not_allowed', 'Journal "' . mb_substr((string) $journal, 0, 64) . '" is not available to this credential.');
    }

    /** Roles of the account that work on a journal; the tool's roles must meet one of them. */
    public function requireRoles(Context $context, array $roleIds, string $what = 'This operation'): void
    {
        if (!$this->hasAnyRole($context->getId(), $roleIds)) {
            throw ToolError::denied('role_required', "{$what} needs a role the account does not have in this journal.");
        }
    }

    /**
     * A submission of the journal the account can open: same journal (checked on the server, not
     * trusted from the agent), and at least one workflow stage accessible to the account.
     */
    public function requireSubmission(Context $context, mixed $submissionId): Submission
    {
        $submissionId = (int) $submissionId;
        $submission = $submissionId > 0 ? Repo::submission()->get($submissionId) : null;
        if (!$submission || (int) $submission->getData('contextId') !== $context->getId()) {
            throw ToolError::notFound('Submission');
        }
        if (!$this->accessibleStages($context, $submission)) {
            throw ToolError::notFound('Submission');
        }
        return $submission;
    }

    /**
     * Stages of the submission the account can work on, with the roles it has in each.
     *
     * @return array<int, int[]>
     */
    public function accessibleStages(Context $context, Submission $submission): array
    {
        $roles = array_values(array_intersect($this->rolesIn($context->getId()), self::EDITORIAL_ROLES));
        if (!$roles) {
            return [];
        }
        return Repo::user()->getAccessibleWorkflowStages($this->user->getId(), $context->getId(), $submission, $roles);
    }

    /** The account works on that stage of the submission in one of the roles. */
    public function requireStageRole(Context $context, Submission $submission, int $stageId, array $roleIds, string $what = 'This operation'): void
    {
        $stages = $this->accessibleStages($context, $submission);
        if (!array_intersect($stages[$stageId] ?? [], $roleIds)) {
            throw ToolError::denied('stage_access_required', "{$what} needs an editorial assignment on this stage of the submission.");
        }
    }
}
