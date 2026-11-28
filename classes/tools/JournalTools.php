<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/JournalTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class JournalTools
 *
 * @brief Where the agent is: the journals of the credential, and the settings of a journal an
 *  editor works with (sections, user groups, file types, review settings).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\McpController;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\submission\GenreDAO;
use PKP\userGroup\UserGroup;

class JournalTools
{
    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                'list_journals',
                'List journals',
                'Journals this credential can use now, with the roles of the bound OJS account in each. Use the "path" as the "journal" argument of the other tools.',
                'journal',
                ['properties' => []],
                ToolRegistry::EDITORS,
                self::listJournals(...),
                needsJournal: false,
            ),
            new ToolDefinition(
                'get_journal',
                'Journal settings',
                'Settings of a journal an editor works with: sections, user groups (for assigning participants), file types (genres), review defaults, languages and contact.',
                'journal',
                ['properties' => []],
                ToolRegistry::EDITORS,
                self::getJournal(...),
            ),
        ];
    }

    public static function listJournals(ToolContext $ctx, array $args): array
    {
        $request = Application::get()->getRequest();
        $journals = [];
        foreach ($ctx->session->contexts() as $context) {
            $journals[] = [
                'journalId' => $context->getId(),
                'path' => $context->getPath(),
                'name' => $context->getLocalizedName(),
                'acronym' => $context->getLocalizedData('acronym'),
                'url' => $request->getDispatcher()->url($request, PKPApplication::ROUTE_PAGE, $context->getPath()),
                'roles' => Roles::names($ctx->session->rolesIn($context->getId())),
                'primaryLocale' => $context->getPrimaryLocale(),
            ];
        }
        return [
            'account' => ['userId' => $ctx->session->user->getId(), 'username' => $ctx->session->user->getUsername(), 'fullName' => $ctx->session->user->getFullName()],
            'credential' => ['credentialId' => $ctx->session->credential->id, 'name' => $ctx->session->credential->name, 'confirmWrites' => $ctx->session->credential->confirmWrites],
            'journals' => $journals,
        ];
    }

    public static function getJournal(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $sections = [];
        foreach (Repo::section()->getCollector()->filterByContextIds([$context->getId()])->getMany() as $section) {
            $sections[] = [
                'sectionId' => $section->getId(),
                'title' => $section->getLocalizedTitle(),
                'abbrev' => $section->getLocalizedAbbrev(),
                'inactive' => (bool) $section->getIsInactive(),
                'editorRestricted' => (bool) $section->getEditorRestricted(),
                'wordCount' => $section->getData('wordCount') ?: null,
                'reviewFormId' => $section->getData('reviewFormId') ?: null,
            ];
        }

        $userGroups = [];
        foreach (UserGroup::with('userGroupStages')->withContextIds([$context->getId()])->get() as $group) {
            $userGroups[] = [
                'userGroupId' => $group->id,
                'name' => $group->getLocalizedData('name'),
                'abbrev' => $group->getLocalizedData('abbrev'),
                'role' => Roles::name((int) $group->roleId),
                'stages' => array_values(array_filter(array_map(fn ($s) => Formatter::stageName((int) $s->stageId), $group->userGroupStages->all()))),
                'recommendOnly' => (bool) $group->recommendOnly,
                'permitMetadataEdit' => (bool) $group->permitMetadataEdit,
            ];
        }

        /** @var GenreDAO $genreDao */
        $genreDao = DAORegistry::getDAO('GenreDAO');
        $genres = [];
        foreach ($genreDao->getByContextId($context->getId())->toArray() as $genre) {
            $genres[] = [
                'genreId' => $genre->getId(),
                'name' => $genre->getLocalizedName(),
                'category' => $genre->getCategory(),
                'dependent' => (bool) $genre->getDependent(),
                'supplementary' => (bool) $genre->getSupplementary(),
                'required' => (bool) $genre->getRequired(),
            ];
        }

        $reviewForms = [];
        $reviewFormDao = DAORegistry::getDAO('ReviewFormDAO'); /** @var \PKP\reviewForm\ReviewFormDAO $reviewFormDao */
        foreach ($reviewFormDao->getActiveByAssocId(Application::getContextAssocType(), $context->getId())->toArray() as $form) {
            $reviewForms[] = ['reviewFormId' => $form->getId(), 'title' => $form->getLocalizedTitle()];
        }

        $request = Application::get()->getRequest();
        return array_filter([
            'journalId' => $context->getId(),
            'path' => $context->getPath(),
            'name' => $context->getLocalizedName(),
            'acronym' => $context->getLocalizedData('acronym'),
            'onlineIssn' => $context->getData('onlineIssn'),
            'printIssn' => $context->getData('printIssn'),
            'publisher' => $context->getData('publisherInstitution'),
            'contact' => array_filter(['name' => $context->getData('contactName'), 'email' => $context->getData('contactEmail')]),
            'primaryLocale' => $context->getPrimaryLocale(),
            'submissionLocales' => $context->getSupportedSubmissionLocales(),
            'formLocales' => $context->getSupportedFormLocales(),
            'mcpEndpoint' => $request->getDispatcher()->url($request, PKPApplication::ROUTE_API, $context->getPath(), McpController::HANDLER_PATH),
            'review' => [
                'defaultReviewMethod' => ReviewTools::methodName((int) $context->getData('defaultReviewMode')),
                'responseWeeks' => (int) $context->getData('numWeeksPerResponse'),
                'reviewWeeks' => (int) $context->getData('numWeeksPerReview'),
                'reviewForms' => $reviewForms,
            ],
            'stages' => array_values(Formatter::STAGES),
            'sections' => $sections,
            'userGroups' => $userGroups,
            'genres' => $genres,
        ], fn ($v) => $v !== null && $v !== []);
    }
}
