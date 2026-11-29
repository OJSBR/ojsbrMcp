<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/ci/setup.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Helpers for the integration test of the CI (.github/actions/tests.sh), run from the OJS folder
 * against the PKP test dataset. Every command prints one line of JSON.
 *
 *   php plugins/generic/ojsbrMcp/tests/ci/setup.php install
 *       registers the plugin version, creates the tables, makes sure there are two journals,
 *       enables the plugin in all of them; prints the journals and a manager of the first one
 *   php plugins/generic/ojsbrMcp/tests/ci/setup.php credential <username> <name> <journalPaths,> <tools,|all|read> [noconfirm]
 *   php plugins/generic/ojsbrMcp/tests/ci/setup.php revoke <credentialId>
 *   php plugins/generic/ojsbrMcp/tests/ci/setup.php audit <credentialId>
 *   php plugins/generic/ojsbrMcp/tests/ci/setup.php remove-role|add-role <username> <journalPath> <roleId>
 */

require dirname(__DIR__, 5) . '/tools/bootstrap.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\migration\SchemaMigration;
use APP\plugins\generic\ojsbrMcp\classes\security\CredentialRepository;
use APP\plugins\generic\ojsbrMcp\classes\tools\bridges\BridgeRegistry;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\site\VersionCheck;
use PKP\userGroup\relationships\UserUserGroup;
use PKP\userGroup\UserGroup;

class OjsbrMcpCiSetup extends \PKP\cliTool\CommandLineTool
{
    public const SECOND_JOURNAL = 'ojsbrmcpci';

    public function execute()
    {
        $args = $this->argv;
        $command = array_shift($args);
        $result = match ($command) {
            'install' => $this->install(),
            'credential' => $this->credential(...$args),
            'revoke' => ['revoked' => (new CredentialRepository())->revoke((int) $args[0], 1)],
            'audit' => $this->audit((int) $args[0]),
            'remove-role', 'add-role' => $this->role($command, ...$args),
            default => throw new \InvalidArgumentException("Unknown command {$command}"),
        };
        echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function install(): array
    {
        $pluginDir = dirname(__DIR__, 2);
        $version = VersionCheck::getValidPluginVersionInfo($pluginDir . '/version.xml');
        $versionDao = DAORegistry::getDAO('VersionDAO'); /** @var \PKP\site\VersionDAO $versionDao */
        $versionDao->insertVersion($version, true);
        if (!SchemaMigration::installed()) {
            (new SchemaMigration())->up();
        }

        $contextDao = Application::getContextDAO();
        $admin = Repo::user()->getByUsername('admin', true);
        Registry::set('user', $admin);
        if (!$contextDao->getByPath(self::SECOND_JOURNAL)) {
            $first = $contextDao->getAll()->toIterator()->current();
            $locale = $first->getPrimaryLocale();
            $context = $contextDao->newDataObject();
            $context->setData('urlPath', self::SECOND_JOURNAL);
            $context->setData('name', [$locale => 'ojsbrMcp CI']);
            $context->setData('acronym', [$locale => 'MCPCI']);
            $context->setData('contactName', 'CI');
            $context->setData('contactEmail', 'ci@example.org');
            $context->setData('enabled', true);
            $context->setData('primaryLocale', $locale);
            foreach (['supportedLocales', 'supportedFormLocales', 'supportedSubmissionLocales', 'supportedSubmissionMetadataLocales'] as $key) {
                $context->setData($key, [$locale]);
            }
            $context = app()->get('context')->add($context, Application::get()->getRequest());
            // Nobody has a role in the second journal (OJS makes its creator a manager).
            $groups = UserGroup::withContextIds([$context->getId()])->pluck('user_group_id')->all();
            UserUserGroup::withUserGroupIds($groups)->delete();
        }

        $plugin = PluginRegistry::loadPlugin('generic', 'ojsbrMcp');
        $journals = [];
        foreach ($contextDao->getAll()->toIterator() as $context) {
            $plugin->updateSetting($context->getId(), 'enabled', true, 'bool');
            $journals[] = ['id' => $context->getId(), 'path' => $context->getPath()];
        }
        $plugin->syncSiteEnabled();
        usort($journals, fn ($a, $b) => $a['id'] <=> $b['id']);

        // A manager of the first journal who is not a site administrator (they reach every journal).
        $first = $journals[0]['id'];
        $managerGroups = UserGroup::withContextIds([$first])->withRoleIds([Role::ROLE_ID_MANAGER])->pluck('user_group_id')->all();
        $adminGroups = UserGroup::withRoleIds([Role::ROLE_ID_SITE_ADMIN])->pluck('user_group_id')->all();
        $manager = DB::table('user_user_groups as uug')
            ->join('users as u', 'u.user_id', '=', 'uug.user_id')
            ->whereIn('uug.user_group_id', $managerGroups)
            ->whereNotIn('u.user_id', DB::table('user_user_groups')->whereIn('user_group_id', $adminGroups)->select('user_id'))
            ->where('u.disabled', 0)
            ->orderBy('u.user_id')
            ->value('u.username');

        // Tools of OJSBR plugins: the ones whose plugin is not on in the first journal must be hidden.
        $hidden = array_values(array_map(
            fn ($t) => $t->name,
            array_filter(ToolRegistry::all(), fn ($t) => $t->plugin !== null && !BridgeRegistry::pluginEnabled($t->plugin, $first))
        ));

        return [
            'version' => $version->getVersionString(),
            'tables' => SchemaMigration::installed(),
            'siteEnabled' => (bool) $plugin->getSetting(Application::SITE_CONTEXT_ID, 'enabled'),
            'journals' => $journals,
            'manager' => $manager,
            'tools' => count(ToolRegistry::all()),
            'hiddenBridgeTools' => $hidden,
        ];
    }

    private function credential(string $username, string $name, string $paths, string $tools, string $flag = ''): array
    {
        $user = Repo::user()->getByUsername($username, true);
        $contextIds = array_map(fn ($p) => Application::getContextDAO()->getByPath($p)->getId(), explode(',', $paths));
        $names = match ($tools) {
            'all' => array_keys(ToolRegistry::all()),
            'read' => ToolRegistry::readOnlyNames(),
            default => explode(',', $tools),
        };
        [$credential, $token] = (new CredentialRepository())->create($user->getId(), $name, $contextIds, $names, $flag !== 'noconfirm', null, $user->getId());
        return ['id' => $credential->id, 'token' => $token];
    }

    /** The audit rows of a credential, and whether any audit row anywhere holds a token. */
    private function audit(int $credentialId): array
    {
        $rows = DB::table('ojsbr_mcp_audit')->where('credential_id', $credentialId)->orderBy('audit_id')->get();
        $all = json_encode(DB::table('ojsbr_mcp_audit')->get()->all());
        return [
            'rows' => $rows->map(fn ($r) => (array) $r)->all(),
            'tokenLeaked' => (bool) preg_match('/ojsmcp_[A-Za-z0-9_-]{20,}/', $all),
        ];
    }

    private function role(string $command, string $username, string $path, string $roleId): array
    {
        $user = Repo::user()->getByUsername($username, true);
        $context = Application::getContextDAO()->getByPath($path);
        $group = UserGroup::withContextIds([$context->getId()])->withRoleIds([(int) $roleId])->orderBy('user_group_id')->first();
        if ($command === 'remove-role') {
            UserUserGroup::withUserId($user->getId())->withUserGroupIds([$group->id])->delete();
        } else {
            Repo::userGroup()->assignUserToGroup($user->getId(), $group->id);
        }
        return ['done' => true];
    }
}

(new OjsbrMcpCiSetup($argv ?? []))->execute();
