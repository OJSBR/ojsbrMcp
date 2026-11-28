<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/CustomMetadataBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CustomMetadataBridge
 *
 * @brief customMetadata: the extra metadata fields of the journal and their values on a version
 *  of a submission (stored as publication properties; editor-only fields stay editor-only).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;
use APP\plugins\generic\ojsbrMcp\classes\tools\PublicationTools;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use APP\submission\Submission;

class CustomMetadataBridge extends Bridge
{
    public function folder(): string
    {
        return 'customMetadata';
    }

    public function settings(): array
    {
        return ['customFieldsDefinition' => ['type' => 'string', 'description' => 'One field per line: key | Label | text|textarea | multilingual (yes/no) | editors (only editors edit). Lines starting with # are comments.']];
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'custom_metadata_get',
                'Extra metadata fields',
                'customMetadata: the extra metadata fields of the journal (key, label, type, multilingual, editors only) and, with submissionId, their values on a version.',
                'ojsbr',
                ['properties' => ['submissionId' => ['type' => 'integer'], 'publicationId' => ['type' => 'integer']]],
                ToolRegistry::EDITORS,
                fn (ToolContext $ctx, array $args) => $this->get($ctx),
            ),
            new ToolDefinition(
                'custom_metadata_set',
                'Fill extra metadata',
                'customMetadata: set extra metadata fields on an unpublished version (values: key => text, or key => {locale: text} for multilingual fields).',
                'ojsbr',
                ['properties' => ['submissionId' => ['type' => 'integer'], 'publicationId' => ['type' => 'integer'], 'values' => ['type' => 'object']], 'required' => ['submissionId', 'values']],
                ToolRegistry::EDITORS,
                fn (ToolContext $ctx, array $args) => $this->set($ctx),
                write: true,
            ),
        ];
    }

    protected function fields(): array
    {
        $fields = [];
        foreach ($this->plugin()->getCustomFields() as $field) {
            $fields[$field['key']] = $field;
        }
        return $fields;
    }

    public function get(ToolContext $ctx): array
    {
        $fields = $this->fields();
        $out = ['fields' => array_values($fields)];
        if ($ctx->arg('submissionId') !== null) {
            $publication = PublicationTools::publication($ctx, $ctx->submission());
            $values = [];
            foreach ($fields as $key => $field) {
                $values[$key] = $field['multilingual'] ? Formatter::multilingual($publication->getData($key)) : $publication->getData($key);
            }
            $out['publicationId'] = $publication->getId();
            $out['values'] = $values;
        }
        return $out;
    }

    public function set(ToolContext $ctx): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = PublicationTools::publication($ctx, $submission);
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::denied('published', 'A published version cannot be changed: create_publication_version first.');
        }
        if (!Repo::submission()->canEditPublication($submission->getId(), $ctx->session->user->getId())) {
            throw ToolError::denied('cannot_edit_publication', 'The account may not edit the metadata of this submission.');
        }
        $fields = $this->fields();
        $values = (array) $ctx->arg('values', []);
        $params = [];
        foreach ($values as $key => $value) {
            if (!isset($fields[$key])) {
                throw ToolError::invalid('unknown_field', "\"{$key}\" is not an extra field of the journal.");
            }
            if ($fields[$key]['multilingual'] && !is_array($value)) {
                throw ToolError::invalid('invalid_argument', "\"{$key}\" is multilingual: give {locale: text}.");
            }
            $params[$key] = $fields[$key]['multilingual'] ? array_merge((array) $publication->getData($key), $value) : (string) $value;
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field.');
        }
        $errors = Repo::publication()->validate($publication, $params, $submission, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the values: ' . json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Set " . implode(', ', array_keys($params)) . " on submission {$submission->getId()}.", ['values' => $params]);
        }
        Repo::publication()->edit($publication, $params);
        return ['applied' => true, 'publicationId' => $publication->getId(), 'changed' => array_keys($params)];
    }
}
