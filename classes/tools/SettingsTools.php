<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/SettingsTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SettingsTools
 *
 * @brief Journal settings for managers: reading and changing a fixed list of settings (texts
 *  of the journal, policies, guidelines, contact, ISSN, review defaults, license, submissions on
 *  or off) through the core's context service (validate() then edit(), as the settings forms),
 *  and creating or changing sections.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use PKP\services\interfaces\EntityWriteInterface;

class SettingsTools
{
    /** Multilingual texts (HTML where OJS allows it). */
    public const TEXT_SETTINGS = ['name', 'acronym', 'abbreviation', 'description', 'about', 'authorGuidelines', 'submissionChecklist', 'copyrightNotice', 'privacyStatement', 'openAccessPolicy', 'reviewGuidelines', 'competingInterests', 'contactAffiliation', 'beginSubmissionHelp', 'searchDescription'];

    /** Other settings and their JSON types. */
    public const VALUE_SETTINGS = [
        'contactName' => 'string', 'contactEmail' => 'string', 'contactPhone' => 'string',
        'supportName' => 'string', 'supportEmail' => 'string', 'supportPhone' => 'string',
        'onlineIssn' => 'string', 'printIssn' => 'string', 'publisherInstitution' => 'string', 'mailingAddress' => 'string', 'country' => 'string',
        'numWeeksPerResponse' => 'integer', 'numWeeksPerReview' => 'integer', 'defaultReviewMode' => 'integer',
        'restrictReviewerFileAccess' => 'boolean', 'reviewerAccessKeysEnabled' => 'boolean', 'notifyAllAuthors' => 'boolean',
        'licenseUrl' => 'string', 'copyrightHolderType' => 'string', 'copyrightYearBasis' => 'string',
        'enableDois' => 'boolean', 'doiPrefix' => 'string',
        'disableSubmissions' => 'boolean', 'enableAnnouncements' => 'boolean', 'itemsPerPage' => 'integer', 'emailSignature' => 'string',
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $settings = [];
        foreach (self::TEXT_SETTINGS as $key) {
            $settings[$key] = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => text.'];
        }
        foreach (self::VALUE_SETTINGS as $key => $type) {
            $settings[$key] = ['type' => $type];
        }
        $settings['defaultReviewMode']['description'] = '1 anonymous reviewer, 2 double anonymous, 3 open.';
        $settings['copyrightHolderType']['description'] = 'author, context or other.';
        $settings['copyrightYearBasis']['description'] = 'issue or submission.';
        $settings['doiPrefix']['description'] = 'DOI prefix of the journal, e.g. 10.12345.';
        $section = [
            'title' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'abbrev' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'policy' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'identifyType' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'isInactive' => ['type' => 'boolean', 'description' => 'Closed to new submissions.'],
            'editorRestricted' => ['type' => 'boolean', 'description' => 'Only editors can submit.'],
            'metaReviewed' => ['type' => 'boolean', 'description' => 'Peer reviewed.'],
            'metaIndexed' => ['type' => 'boolean'],
            'abstractsNotRequired' => ['type' => 'boolean'],
            'hideTitle' => ['type' => 'boolean'],
            'hideAuthor' => ['type' => 'boolean'],
            'wordCount' => ['type' => 'integer', 'description' => 'Abstract word limit (0: none).'],
            'reviewFormId' => ['type' => 'integer'],
        ];
        return [
            new ToolDefinition(
                'get_journal_settings',
                'Journal settings (full)',
                'The editable settings of the journal: names and description, about, author and review guidelines, submission checklist, policies (copyright, privacy, open access, competing interests), contact and support, ISSN, publisher, review defaults, license, whether submissions are open.',
                'settings',
                ['properties' => ['keys' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only these settings.']]],
                ToolRegistry::MANAGERS,
                self::getSettings(...),
            ),
            new ToolDefinition(
                'update_journal_settings',
                'Change journal settings',
                'Change settings of the journal (only the keys given; multilingual texts replace the given locales). Validated by OJS as in the settings forms.',
                'settings',
                ['properties' => $settings],
                ToolRegistry::MANAGERS,
                self::updateSettings(...),
                write: true,
            ),
            new ToolDefinition(
                'create_section',
                'Create section',
                'Create a section of the journal.',
                'settings',
                ['properties' => $section, 'required' => ['title', 'abbrev']],
                ToolRegistry::MANAGERS,
                self::createSection(...),
                write: true,
            ),
            new ToolDefinition(
                'update_section',
                'Change section',
                'Change a section (sectionId from get_journal): titles, policy, open or closed to submissions, peer review, abstract word limit.',
                'settings',
                ['properties' => ['sectionId' => ['type' => 'integer']] + $section, 'required' => ['sectionId']],
                ToolRegistry::MANAGERS,
                self::updateSection(...),
                write: true,
            ),
        ];
    }

    public static function getSettings(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $keys = array_merge(self::TEXT_SETTINGS, array_keys(self::VALUE_SETTINGS));
        $only = array_values(array_intersect($keys, (array) $ctx->arg('keys', [])));
        $out = ['journal' => $context->getPath()];
        foreach ($only ?: $keys as $key) {
            $value = $context->getData($key);
            $out[$key] = in_array($key, self::TEXT_SETTINGS, true) ? Formatter::multilingual($value) : $value;
        }
        return array_filter($out, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** The settings of the arguments, typed, or an error naming an unknown key. */
    protected static function params(array $args, array $textKeys, array $valueKeys, array $ignore = ['journal', 'confirm']): array
    {
        $params = [];
        foreach ($args as $key => $value) {
            if (in_array($key, $ignore, true)) {
                continue;
            }
            if (in_array($key, $textKeys, true)) {
                if (!is_array($value)) {
                    throw ToolError::invalid('invalid_argument', "\"{$key}\" must be an object locale => text.");
                }
                $params[$key] = array_map(fn ($v) => $v === null ? null : (string) $v, $value);
            } elseif (isset($valueKeys[$key])) {
                $params[$key] = $value === null ? null : match ($valueKeys[$key]) {
                    'integer' => (int) $value,
                    'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                    default => (string) $value,
                };
            } else {
                throw ToolError::invalid('unknown_setting', "\"{$key}\" cannot be changed with this tool.");
            }
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one setting to change.');
        }
        return $params;
    }

    public static function updateSettings(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $params = self::params($args, self::TEXT_SETTINGS, self::VALUE_SETTINGS);
        $service = app()->get('context');
        $errors = $service->validate(EntityWriteInterface::VALIDATE_ACTION_EDIT, $params, $context->getSupportedFormLocales(), $context->getPrimaryLocale());
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the settings: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        foreach ($params as $key => $value) {
            $changes[$key] = ['before' => $context->getData($key), 'after' => $value];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the journal settings ' . implode(', ', array_keys($params)) . '.', ['changes' => $changes]);
        }
        // Multilingual values merge into the other locales, as the settings forms send them.
        foreach (self::TEXT_SETTINGS as $key) {
            if (isset($params[$key])) {
                $params[$key] = array_merge((array) $context->getData($key), $params[$key]);
            }
        }
        $service->edit($context, $params, Application::get()->getRequest());
        return ['applied' => true, 'changed' => array_keys($changes)];
    }

    protected static function sectionParams(array $args): array
    {
        $text = ['title', 'abbrev', 'policy', 'identifyType'];
        $values = ['isInactive' => 'boolean', 'editorRestricted' => 'boolean', 'metaReviewed' => 'boolean', 'metaIndexed' => 'boolean', 'abstractsNotRequired' => 'boolean', 'hideTitle' => 'boolean', 'hideAuthor' => 'boolean', 'wordCount' => 'integer', 'reviewFormId' => 'integer'];
        return self::params($args, $text, $values, ['journal', 'confirm', 'sectionId']);
    }

    public static function createSection(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $params = self::sectionParams($args) + ['contextId' => $context->getId(), 'metaReviewed' => true, 'metaIndexed' => true, 'sequence' => REALLY_BIG_NUMBER];
        $errors = Repo::section()->validate(null, $params, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the section: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Create the section "' . Formatter::localized($params['title']) . '".', $params);
        }
        $id = Repo::section()->add(Repo::section()->newDataObject($params));
        return ['applied' => true, 'sectionId' => $id];
    }

    public static function updateSection(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $section = Repo::section()->get($ctx->requireInt('sectionId'), $context->getId());
        if (!$section) {
            throw ToolError::notFound('Section');
        }
        $params = self::sectionParams($args);
        foreach (['title', 'abbrev', 'policy', 'identifyType'] as $key) {
            if (isset($params[$key])) {
                $params[$key] = array_merge((array) $section->getData($key), $params[$key]);
            }
        }
        $errors = Repo::section()->validate($section, $params, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the change: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        foreach ($params as $key => $value) {
            $changes[$key] = ['before' => $section->getData($key), 'after' => $value];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the section "' . $section->getLocalizedTitle() . '".', ['changes' => $changes]);
        }
        Repo::section()->edit($section, $params);
        return ['applied' => true, 'sectionId' => $section->getId(), 'changed' => array_keys($changes)];
    }
}
