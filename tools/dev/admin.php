<?php

/**
 * Test helpers for the dev OJS (not shipped):
 *   php plugins/generic/ojsbrMcp/tools/dev/admin.php credential <username> <name> <journalPaths,> <tools,|all|read> [noconfirm]
 *   php plugins/generic/ojsbrMcp/tools/dev/admin.php revoke <credentialId>
 *   php plugins/generic/ojsbrMcp/tools/dev/admin.php disable|enable <username>
 *   php plugins/generic/ojsbrMcp/tools/dev/admin.php remove-role|add-role <username> <journalPath> <roleId>
 */

require '/var/www/html/tools/bootstrap.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\security\CredentialRepository;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use PKP\userGroup\relationships\UserUserGroup;
use PKP\userGroup\UserGroup;

class OjsbrMcpAdminTool extends \PKP\cliTool\CommandLineTool
{
    public function execute()
    {
        $args = $this->argv;
        $command = array_shift($args);
        switch ($command) {
            case 'credential':
                [$username, $name, $paths, $tools] = $args;
                $user = Repo::user()->getByUsername($username, true);
                $contextIds = array_map(fn ($p) => Application::getContextDAO()->getByPath($p)->getId(), explode(',', $paths));
                $names = match ($tools) {
                    'all' => array_keys(ToolRegistry::all()),
                    'read' => ToolRegistry::readOnlyNames(),
                    default => explode(',', $tools),
                };
                [$credential, $token] = (new CredentialRepository())->create($user->getId(), $name, $contextIds, $names, ($args[4] ?? '') !== 'noconfirm', null, $user->getId());
                echo $credential->id . ' ' . $token . "\n";
                break;
            case 'revoke':
                echo (new CredentialRepository())->revoke((int) $args[0], 1) ? "revoked\n" : "not revoked\n";
                break;
            case 'disable':
            case 'enable':
                $user = Repo::user()->getByUsername($args[0], true);
                Repo::user()->edit($user, ['disabled' => $command === 'disable']);
                echo "{$command}d\n";
                break;
            case 'remove-role':
            case 'add-role':
                $user = Repo::user()->getByUsername($args[0], true);
                $context = Application::getContextDAO()->getByPath($args[1]);
                $group = UserGroup::withContextIds([$context->getId()])->withRoleIds([(int) $args[2]])->orderBy('user_group_id')->first();
                if ($command === 'remove-role') {
                    UserUserGroup::withUserId($user->getId())->withUserGroupIds([$group->id])->delete();
                } else {
                    Repo::userGroup()->assignUserToGroup($user->getId(), $group->id);
                }
                echo "done\n";
                break;
        }
    }
}

(new OjsbrMcpAdminTool($argv ?? []))->execute();
