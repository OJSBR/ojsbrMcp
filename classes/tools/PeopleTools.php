<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/PeopleTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PeopleTools
 *
 * @brief Users of a journal, for its managers: a profile with roles, inviting people to roles
 *  (the 3.5 invitation flow, UserRoleAssignmentInvite: the person accepts by email), adding and
 *  removing roles of existing accounts, disabling and editing accounts. Changing an account
 *  needs Validation::canAdminister(), as in the core's user grid: a journal manager can only
 *  change people whose roles are all in journals they manage.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use Carbon\Carbon;
use PKP\core\Core;
use PKP\invitation\core\enums\ValidationContext;
use PKP\invitation\invitations\userRoleAssignment\UserRoleAssignmentInvite;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\user\User;
use PKP\userGroup\relationships\UserUserGroup;
use PKP\userGroup\UserGroup;

class PeopleTools
{
    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $userId = ['type' => 'integer', 'description' => 'User ID (search_users).'];
        $groups = ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'User group IDs of this journal (get_journal userGroups).'];
        $multilingual = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => text.'];
        return [
            new ToolDefinition(
                'get_user',
                'User profile',
                'A user of the journal: names, email, affiliation, ORCID, country, review interests, the user groups the person has in this journal (with dates), whether the account is disabled, registration and last login.',
                'users',
                ['properties' => ['userId' => $userId], 'required' => ['userId']],
                ToolRegistry::MANAGERS,
                self::getUser(...),
            ),
            new ToolDefinition(
                'invite_user',
                'Invite to roles',
                'Invite a person to one or more user groups of the journal with the OJS invitation flow: the person receives an email and accepts (creating an account if needed). Give an email for someone new, or userId for an existing account.',
                'users',
                ['properties' => [
                    'email' => ['type' => 'string'],
                    'userId' => $userId,
                    'userGroupIds' => $groups,
                    'givenName' => $multilingual,
                    'familyName' => $multilingual,
                    'affiliation' => $multilingual,
                    'country' => ['type' => 'string', 'description' => 'ISO 3166-1 alpha-2.'],
                    'masthead' => ['type' => 'boolean', 'description' => 'Show on the journal masthead. Default false.'],
                    'subject' => ['type' => 'string'],
                    'body' => ['type' => 'string', 'description' => 'HTML; default the journal template USER_ROLE_ASSIGNMENT_INVITATION.'],
                ], 'required' => ['userGroupIds']],
                ToolRegistry::MANAGERS,
                self::inviteUser(...),
                write: true,
            ),
            new ToolDefinition(
                'assign_user_roles',
                'Add roles',
                'Add an existing account to user groups of the journal directly (no invitation), e.g. make a registered user a reviewer.',
                'users',
                ['properties' => ['userId' => $userId, 'userGroupIds' => $groups, 'masthead' => ['type' => 'boolean']], 'required' => ['userId', 'userGroupIds']],
                ToolRegistry::MANAGERS,
                self::assignRoles(...),
                write: true,
            ),
            new ToolDefinition(
                'remove_user_roles',
                'Remove roles',
                'End the membership of a user in user groups of the journal (the history of past roles is kept, as in OJS 3.5).',
                'users',
                ['properties' => ['userId' => $userId, 'userGroupIds' => $groups], 'required' => ['userId', 'userGroupIds']],
                ToolRegistry::MANAGERS,
                self::removeRoles(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'set_user_status',
                'Disable or enable account',
                'Disable an account (the person can no longer log in) or enable it again. Only for accounts the bound account may administer.',
                'users',
                ['properties' => ['userId' => $userId, 'disabled' => ['type' => 'boolean'], 'reason' => ['type' => 'string', 'description' => 'Shown to the person when they try to log in.']], 'required' => ['userId', 'disabled']],
                ToolRegistry::MANAGERS,
                self::setStatus(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'update_user',
                'Edit account',
                'Change the profile of an account: names, email, affiliation, country, ORCID URL, phone, biography, review interests. Only for accounts the bound account may administer.',
                'users',
                ['properties' => [
                    'userId' => $userId,
                    'givenName' => $multilingual,
                    'familyName' => $multilingual,
                    'preferredPublicName' => $multilingual,
                    'affiliation' => $multilingual,
                    'biography' => $multilingual,
                    'email' => ['type' => 'string'],
                    'country' => ['type' => 'string'],
                    'phone' => ['type' => 'string'],
                    'url' => ['type' => 'string'],
                    'interests' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Replaces the review interests.'],
                ], 'required' => ['userId']],
                ToolRegistry::MANAGERS,
                self::updateUser(...),
                write: true,
            ),
        ];
    }

    /** A user with a role in this journal (or an administrator). */
    protected static function user(ToolContext $ctx): User
    {
        $user = Repo::user()->get($ctx->requireInt('userId'), true);
        if (!$user) {
            throw ToolError::notFound('User');
        }
        $inJournal = UserGroup::withContextIds([$ctx->context()->getId()])->withUserIds([$user->getId()])->exists();
        if (!$inJournal && !$ctx->session->isSiteAdmin()) {
            throw ToolError::notFound('User');
        }
        return $user;
    }

    /** Validation::canAdminister: managers change only people whose roles are all in journals they manage. */
    protected static function requireAdminister(ToolContext $ctx, User $user): void
    {
        if ($user->getId() === $ctx->session->user->getId()) {
            throw ToolError::denied('own_account', 'An agent cannot change the account it acts as.');
        }
        if (!Validation::canAdminister($user->getId(), $ctx->session->user->getId())) {
            throw ToolError::denied('cannot_administer', 'The account may not administer this user (the user has roles outside the journals it manages, or is an administrator).');
        }
    }

    /** @return array<int, UserGroup> */
    protected static function groups(ToolContext $ctx): array
    {
        $ids = $ctx->intList('userGroupIds');
        if (!$ids) {
            throw ToolError::invalid('missing_argument', '"userGroupIds" is required.');
        }
        $groups = [];
        foreach ($ids as $id) {
            $group = UserGroup::withContextIds([$ctx->context()->getId()])->withUserGroupIds([$id])->first();
            if (!$group) {
                throw ToolError::invalid('invalid_user_group', "User group {$id} not found in this journal.");
            }
            if ((int) $group->roleId === Role::ROLE_ID_MANAGER && !$ctx->session->hasAnyRole($ctx->context()->getId(), ToolRegistry::MANAGERS)) {
                throw ToolError::denied('role_required', 'Only managers can give the manager role.');
            }
            $groups[$id] = $group;
        }
        return $groups;
    }

    public static function profile(User $user, int $contextId): array
    {
        $groups = [];
        foreach (UserUserGroup::withUserId($user->getId())->get() as $membership) {
            $group = UserGroup::withContextIds([$contextId])->withUserGroupIds([(int) $membership->userGroupId])->first();
            if ($group) {
                $groups[] = array_filter([
                    'userGroupId' => $group->id,
                    'name' => $group->getLocalizedData('name'),
                    'role' => Roles::name((int) $group->roleId),
                    'dateStart' => $membership->dateStart ? (string) $membership->dateStart : null,
                    'dateEnd' => $membership->dateEnd ? (string) $membership->dateEnd : null,
                    'masthead' => (bool) $membership->masthead,
                ], fn ($v) => $v !== null);
            }
        }
        return array_filter(Formatter::user($user) + [
            'givenName' => Formatter::multilingual($user->getData('givenName')),
            'familyName' => Formatter::multilingual($user->getData('familyName')),
            'country' => $user->getCountry() ?: null,
            'phone' => $user->getPhone() ?: null,
            'url' => $user->getUrl() ?: null,
            'interests' => Repo::userInterest()->getInterestsString($user) ?: null,
            'disabled' => (bool) $user->getDisabled(),
            'disabledReason' => $user->getDisabledReason() ?: null,
            'dateRegistered' => $user->getDateRegistered(),
            'dateLastLogin' => $user->getDateLastLogin(),
            'userGroups' => $groups,
        ], fn ($v) => $v !== null && $v !== []);
    }

    public static function getUser(ToolContext $ctx, array $args): array
    {
        return self::profile(self::user($ctx), $ctx->context()->getId());
    }

    public static function inviteUser(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $email = trim((string) $ctx->arg('email', ''));
        $userId = $ctx->intArg('userId');
        if (($email === '') === ($userId === null)) {
            throw ToolError::invalid('invalid_argument', 'Give either "email" (new person) or "userId" (existing account).');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ToolError::invalid('invalid_argument', '"email" is not a valid address.');
        }
        if ($email !== '' && ($existing = Repo::user()->getByEmail($email, true))) {
            throw ToolError::invalid('email_exists', "An account with this email exists (userId {$existing->getId()}): invite it by userId.");
        }
        $invitee = $userId ? self::user($ctx) : null;
        $groups = self::groups($ctx);
        $data = ['userGroupsToAdd' => array_values(array_map(fn ($g) => ['userGroupId' => $g->id, 'masthead' => $ctx->boolArg('masthead'), 'dateStart' => Core::getCurrentDate()], $groups))];
        if (!$invitee) {
            foreach (['givenName', 'familyName', 'affiliation'] as $field) {
                if (is_array($ctx->arg($field))) {
                    $data[$field] = $ctx->arg($field);
                }
            }
            if ($ctx->arg('country')) {
                $data['userCountry'] = strtoupper((string) $ctx->arg('country'));
            }
        }
        if ($ctx->arg('subject') !== null || $ctx->arg('body') !== null) {
            $data['emailComposer'] = array_filter(['subject' => $ctx->arg('subject'), 'body' => $ctx->arg('body')], fn ($v) => $v !== null);
        }
        $plan = [
            'invitee' => $invitee ? Formatter::user($invitee) : ['email' => $email],
            'userGroups' => array_values(array_map(fn ($g) => $g->getLocalizedData('name'), $groups)),
            'email' => $data['emailComposer'] ?? 'journal template USER_ROLE_ASSIGNMENT_INVITATION',
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview('Send an invitation to ' . ($invitee ? $invitee->getFullName() : $email) . ' for ' . implode(', ', $plan['userGroups']) . '.', $plan);
        }

        $invitation = new UserRoleAssignmentInvite();
        $invitation->initialize($invitee?->getId(), $context->getId(), $invitee ? null : $email, $ctx->session->user->getId());
        if (!$invitation->validate($data, ValidationContext::VALIDATION_CONTEXT_POPULATE)) {
            throw ToolError::invalid('validation_failed', 'OJS refused the invitation: ' . implode(' ', $invitation->getErrors()->all()));
        }
        $invitation->fillFromData($data);
        $invitation->getPayload()->sendEmailAddress = $invitee ? $invitee->getEmail() : $email;
        $invitation->getPayload()->inviteStagePayload = $invitation->getPayload()->toArray();
        $invitation->updatePayload();
        if (!$invitation->validate([], ValidationContext::VALIDATION_CONTEXT_INVITE)) {
            throw ToolError::invalid('validation_failed', 'OJS refused the invitation: ' . implode(' ', $invitation->getErrors()->all()));
        }
        $invitation->setExpiryDate(Carbon::now()->addDays(30));
        $invitation->invite();
        return ['applied' => true, 'invitationId' => $invitation->getId(), 'status' => $invitation->getStatus()?->value] + $plan;
    }

    public static function assignRoles(ToolContext $ctx, array $args): array
    {
        $user = self::user($ctx);
        $groups = self::groups($ctx);
        $new = array_filter($groups, fn ($g) => !UserUserGroup::withUserId($user->getId())->withUserGroupIds([$g->id])->withActive()->exists());
        $plan = ['user' => Formatter::user($user), 'add' => array_values(array_map(fn ($g) => $g->getLocalizedData('name'), $new)), 'alreadyIn' => array_values(array_map(fn ($g) => $g->getLocalizedData('name'), array_diff_key($groups, $new)))];
        if (!$new) {
            throw ToolError::invalid('nothing_to_change', 'The user already has these user groups.');
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Add {$user->getFullName()} to " . implode(', ', $plan['add']) . '.', $plan);
        }
        foreach ($new as $group) {
            Repo::userGroup()->assignUserToGroup($user->getId(), $group->id, Core::getCurrentDate(), null, $ctx->boolArg('masthead'));
        }
        return ['applied' => true] + $plan;
    }

    public static function removeRoles(ToolContext $ctx, array $args): array
    {
        $user = self::user($ctx);
        if ($user->getId() === $ctx->session->user->getId()) {
            throw ToolError::denied('own_account', 'An agent cannot change the roles of the account it acts as.');
        }
        $groups = self::groups($ctx);
        $plan = ['user' => Formatter::user($user), 'remove' => array_values(array_map(fn ($g) => $g->getLocalizedData('name'), $groups))];
        if (!$ctx->confirmed()) {
            return $ctx->preview("End {$user->getFullName()}'s membership in " . implode(', ', $plan['remove']) . '.', $plan);
        }
        foreach ($groups as $group) {
            Repo::userGroup()->endAssignments($ctx->context()->getId(), $user->getId(), $group->id);
        }
        return ['applied' => true] + $plan;
    }

    public static function setStatus(ToolContext $ctx, array $args): array
    {
        $user = self::user($ctx);
        self::requireAdminister($ctx, $user);
        $disabled = $ctx->boolArg('disabled');
        $plan = ['user' => Formatter::user($user), 'disabled' => $disabled, 'reason' => $ctx->arg('reason')];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($disabled ? 'Disable' : 'Enable') . " the account of {$user->getFullName()}.", $plan);
        }
        Repo::user()->edit($user, ['disabled' => $disabled, 'disabledReason' => $disabled ? (string) $ctx->arg('reason', '') : null]);
        return ['applied' => true] + $plan;
    }

    public static function updateUser(ToolContext $ctx, array $args): array
    {
        $user = self::user($ctx);
        self::requireAdminister($ctx, $user);
        $params = [];
        foreach (['givenName', 'familyName', 'preferredPublicName', 'affiliation', 'biography'] as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => text.");
                }
                $params[$field] = $args[$field];
            }
        }
        foreach (['email', 'country', 'phone', 'url'] as $field) {
            if (array_key_exists($field, $args)) {
                $params[$field] = $args[$field] === null ? null : trim((string) $args[$field]);
            }
        }
        if (isset($params['email'])) {
            if (!filter_var($params['email'], FILTER_VALIDATE_EMAIL)) {
                throw ToolError::invalid('invalid_argument', '"email" is not a valid address.');
            }
            $other = Repo::user()->getByEmail($params['email'], true);
            if ($other && $other->getId() !== $user->getId()) {
                throw ToolError::invalid('email_exists', 'Another account uses this email.');
            }
        }
        $interests = is_array($ctx->arg('interests')) ? array_values(array_filter(array_map('strval', $ctx->arg('interests')))) : null;
        if (!$params && $interests === null) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field to change.');
        }
        $changes = [];
        foreach ($params as $field => $value) {
            $changes[$field] = ['before' => $user->getData($field), 'after' => $value];
        }
        if ($interests !== null) {
            $changes['interests'] = ['before' => Repo::userInterest()->getInterestsString($user), 'after' => implode(', ', $interests)];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change the account of {$user->getFullName()}.", ['changes' => $changes]);
        }
        if ($params) {
            Repo::user()->edit($user, $params);
        }
        if ($interests !== null) {
            Repo::userInterest()->setInterestsForUser(Repo::user()->get($user->getId(), true), $interests);
        }
        return ['applied' => true, 'changed' => array_keys($changes)];
    }
}
