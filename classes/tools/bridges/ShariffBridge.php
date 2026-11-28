<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ShariffBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ShariffBridge
 *
 * @brief shariff: the share buttons, whose settings are journal properties (not plugin
 *  settings), read and changed through the core's context service.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class ShariffBridge extends Bridge
{
    public const KEYS = [
        'shariffServicesSelected' => 'List of services: twitter, facebook, linkedin, mail, whatsapp, telegram...',
        'shariffThemeSelected' => 'standard, grey or white.',
        'shariffPositionSelected' => 'submission, footer or sidebar.',
        'shariffOrientationSelected' => 'horizontal or vertical.',
        'shariffEnableWCAG' => 'Accessible markup (true/false).',
        'shariffShowBlockHeading' => 'Heading in the block (true/false).',
        'shariffPublicationSharingLink' => 'publicationUrl or doiUrl.',
    ];

    public function folder(): string
    {
        return 'shariff';
    }

    public function tools(): array
    {
        return [new ToolDefinition('share_buttons', 'Share buttons',
            'shariff: read or change the share buttons of the journal: ' . implode(' ', array_map(fn ($k, $d) => "{$k}: {$d}", array_keys(self::KEYS), self::KEYS)),
            'ojsbr', ['properties' => ['values' => ['type' => 'object', 'description' => 'Keys to change; omit to read.']]], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->run($ctx), write: true)];
    }

    public function run(ToolContext $ctx): array
    {
        $this->plugin();
        $context = $ctx->context();
        $current = [];
        foreach (array_keys(self::KEYS) as $key) {
            $current[$key] = $context->getData($key);
        }
        $values = $ctx->arg('values');
        if (!is_array($values) || !$values) {
            return ['settings' => $current];
        }
        if ($unknown = array_diff(array_keys($values), array_keys(self::KEYS))) {
            throw ToolError::invalid('unknown_setting', 'Unknown: ' . implode(', ', $unknown) . '.');
        }
        $errors = app()->get('context')->validate(\PKP\services\interfaces\EntityWriteInterface::VALIDATE_ACTION_EDIT, $values, $context->getSupportedFormLocales(), $context->getPrimaryLocale());
        if ($errors) {
            throw ToolError::invalid('validation_failed', json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the share buttons.', ['before' => array_intersect_key($current, $values), 'after' => $values]);
        }
        app()->get('context')->edit($context, $values, Application::get()->getRequest());
        return ['applied' => true, 'changed' => array_keys($values)];
    }
}
