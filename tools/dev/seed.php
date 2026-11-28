<?php

/**
 * Test data for developing the plugin on the clean OJS of tools/dev/docker-compose.yml:
 * two journals, people with different roles and a few submissions. Idempotent.
 *
 *   docker compose -f tools/dev/docker-compose.yml -p ojsbrmcp exec ojs php plugins/generic/ojsbrMcp/tools/dev/seed.php
 */

require '/var/www/html/tools/bootstrap.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Submission;
use PKP\core\Core;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\userGroup\UserGroup;

class OjsbrMcpSeed extends \PKP\cliTool\CommandLineTool
{
    public function execute()
    {
        $request = Application::get()->getRequest();
        $admin = Repo::user()->getByUsername('admin', true);
        \PKP\core\Registry::set('user', $admin);

        $journals = [];
        foreach (['jornala' => 'Revista A', 'jornalb' => 'Revista B'] as $path => $name) {
            $context = Application::getContextDAO()->getByPath($path);
            if (!$context) {
                $context = Application::getContextDAO()->newDataObject();
                $context->setData('urlPath', $path);
                $context->setData('name', [ 'en' => $name, 'pt_BR' => $name ]);
                $context->setData('acronym', [ 'en' => strtoupper(substr($path, -1)) ]);
                $context->setData('contactName', 'Contato');
                $context->setData('contactEmail', 'contato@example.org');
                $context->setData('enabled', true);
                $context->setData('primaryLocale', 'en');
                $context->setData('supportedLocales', ['en', 'pt_BR']);
                $context->setData('supportedFormLocales', ['en', 'pt_BR']);
                $context->setData('supportedSubmissionLocales', ['en', 'pt_BR']);
                $context->setData('supportedSubmissionMetadataLocales', ['en', 'pt_BR']);
                $context = app()->get('context')->add($context, $request);
            }
            $journals[$path] = $context;
            echo "journal {$path} = {$context->getId()}\n";
        }

        $group = fn ($context, int $roleId) => UserGroup::withContextIds([$context->getId()])->withRoleIds([$roleId])->orderBy('user_group_id')->first();
        $people = [
            'gestor' => ['Gestora', 'Silva', ['jornala' => [Role::ROLE_ID_MANAGER], 'jornalb' => [Role::ROLE_ID_MANAGER]]],
            'editor' => ['Edson', 'Editor', ['jornala' => [Role::ROLE_ID_SUB_EDITOR]]],
            'avaliador' => ['Ana', 'Avaliadora', ['jornala' => [Role::ROLE_ID_REVIEWER], 'jornalb' => [Role::ROLE_ID_REVIEWER]]],
            'autor' => ['Augusto', 'Autor', ['jornala' => [Role::ROLE_ID_AUTHOR], 'jornalb' => [Role::ROLE_ID_AUTHOR]]],
            'copidesque' => ['Clara', 'Copidesque', ['jornala' => [Role::ROLE_ID_SUB_EDITOR]]],
        ];
        $users = [];
        foreach ($people as $username => [$given, $family, $roles]) {
            $user = Repo::user()->getByUsername($username, true);
            if (!$user) {
                $user = Repo::user()->newDataObject();
                $user->setUsername($username);
                $user->setEmail("{$username}@example.org");
                $user->setPassword(\PKP\security\Validation::encryptCredentials($username, 'Senha1234!'));
                $user->setGivenName($given, 'en');
                $user->setFamilyName($family, 'en');
                $user->setCountry('BR');
                $user->setDateRegistered(Core::getCurrentDate());
                $user->setMustChangePassword(false);
                $user->setDisabled(false);
                Repo::user()->add($user);
                $user = Repo::user()->getByUsername($username, true);
            }
            foreach ($roles as $path => $roleIds) {
                foreach ($roleIds as $roleId) {
                    $g = $group($journals[$path], $roleId);
                    if ($username === 'copidesque') {
                        $g = UserGroup::withContextIds([$journals[$path]->getId()])->withRoleIds([Role::ROLE_ID_SUB_EDITOR])->get()->first(fn ($x) => str_contains(strtolower((string) $x->getLocalizedData('name', 'en')), 'copyeditor')) ?? $g;
                    }
                    if (!UserGroup::withUserIds([$user->getId()])->withUserGroupIds([$g->id])->exists()) {
                        Repo::userGroup()->assignUserToGroup($user->getId(), $g->id);
                    }
                }
            }
            $users[$username] = $user;
            echo "user {$username} = {$user->getId()}\n";
        }

        // Enable the plugin in both journals (as the plugins page does).
        $plugin = PluginRegistry::loadPlugin('generic', 'ojsbrMcp');
        if (!\APP\plugins\generic\ojsbrMcp\classes\migration\SchemaMigration::installed()) {
            (new \APP\plugins\generic\ojsbrMcp\classes\migration\SchemaMigration())->up();
        }
        foreach ($journals as $context) {
            $plugin->updateSetting($context->getId(), 'enabled', true, 'bool');
        }
        $plugin->syncSiteEnabled();

        $titles = ['jornala' => ['A1: Inteligência artificial na editoração científica', 'A2: Avaliação por pares aberta no Brasil', 'A3: Métricas alternativas em periódicos', 'A4: Dados abertos de pesquisa', 'A5: Integridade em pesquisa'], 'jornalb' => ['B1: Ciência aberta e periódicos de acesso aberto']];
        foreach ($titles as $path => $list) {
            $context = $journals[$path];
            $section = Repo::section()->getCollector()->filterByContextIds([$context->getId()])->getMany()->first();
            foreach ($list as $title) {
                $exists = Repo::submission()->getCollector()->filterByContextIds([$context->getId()])->searchPhrase(explode(':', $title)[0])->getCount();
                if ($exists) {
                    continue;
                }
                $submission = Repo::submission()->newDataObject([
                    'contextId' => $context->getId(),
                    'locale' => 'en',
                    'stageId' => WORKFLOW_STAGE_ID_SUBMISSION,
                    'status' => Submission::STATUS_QUEUED,
                    'submissionProgress' => '',
                    'dateSubmitted' => Core::getCurrentDate(),
                ]);
                $publication = Repo::publication()->newDataObject([
                    'title' => ['en' => $title],
                    'abstract' => ['en' => '<p>Resumo de teste de ' . htmlspecialchars($title) . '.</p>'],
                    'keywords' => ['en' => [['name' => 'teste'], ['name' => 'mcp']]],
                    'sectionId' => $section->getId(),
                    'locale' => 'en',
                    'version' => 1,
                    'status' => Submission::STATUS_QUEUED,
                ]);
                $id = Repo::submission()->add($submission, $publication, $context);
                $submission = Repo::submission()->get($id);
                $author = Repo::author()->newAuthorFromUser($users['autor'], $submission, $context);
                $author->setData('publicationId', $submission->getCurrentPublication()->getId());
                $author->setUserGroupId($group($context, Role::ROLE_ID_AUTHOR)->id);
                $authorId = Repo::author()->add($author);
                Repo::publication()->edit($submission->getCurrentPublication(), ['primaryContactId' => $authorId]);
                Repo::stageAssignment()->build($id, $group($context, Role::ROLE_ID_AUTHOR)->id, $users['autor']->getId(), false, true);
                if (str_starts_with($title, 'A1')) {
                    Repo::stageAssignment()->build($id, $group($context, Role::ROLE_ID_SUB_EDITOR)->id, $users['editor']->getId(), false, true);
                }
                // A manuscript file.
                $tmp = tempnam(sys_get_temp_dir(), 'seed');
                file_put_contents($tmp, "Manuscrito de teste\n\n{$title}\n\nTexto do artigo para o MCP ler.\n");
                $fileId = app()->get('file')->add($tmp, Repo::submissionFile()->getSubmissionDir($context->getId(), $id) . '/' . uniqid() . '.txt');
                $genre = \PKP\db\DAORegistry::getDAO('GenreDAO')->getByKey('SUBMISSION', $context->getId());
                Repo::submissionFile()->add(Repo::submissionFile()->newDataObject([
                    'fileId' => $fileId, 'submissionId' => $id, 'fileStage' => \PKP\submissionFile\SubmissionFile::SUBMISSION_FILE_SUBMISSION,
                    'genreId' => $genre->getId(), 'name' => ['en' => 'manuscrito.txt'], 'uploaderUserId' => $users['autor']->getId(),
                ]));
                echo "submission {$title} = {$id}\n";
            }
        }
    }
}

(new OjsbrMcpSeed($argv ?? []))->execute();
