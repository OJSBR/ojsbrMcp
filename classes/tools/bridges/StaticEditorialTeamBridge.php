<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/StaticEditorialTeamBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class StaticEditorialTeamBridge
 *
 * @brief staticEditorialTeam: the static editorial team text (the journal's masthead field the
 *  plugin shows), read and written, cleaned by the plugin's own HTML filter.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class StaticEditorialTeamBridge extends Bridge
{
    public function folder(): string
    {
        return 'staticEditorialTeam';
    }

    public function settings(): array
    {
        return DocumentedSettings::all()['staticEditorialTeam']['settings'];
    }

    public function tools(): array
    {
        return [new ToolDefinition('editorial_team_text', 'Editorial team page',
            'staticEditorialTeam: read or replace the static editorial team text of the journal (HTML per locale), shown on the masthead page by the plugin.',
            'ojsbr', ['properties' => ['text' => ['type' => 'object', 'description' => 'locale => HTML; omit to read.']]], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->run($ctx), write: true)];
    }

    public function run(ToolContext $ctx): array
    {
        $context = $ctx->context();
        $plugin = $this->plugin();
        $current = Formatter::multilingual($context->getData('editorialHistory'));
        $text = $ctx->arg('text');
        if (!is_array($text)) {
            return ['mode' => $plugin->getSetting($context->getId(), 'mode') ?: 'staticOnly', 'text' => $current];
        }
        $clean = [];
        foreach ($text as $locale => $html) {
            if (!in_array($locale, $context->getSupportedFormLocales(), true)) {
                throw ToolError::invalid('invalid_locale', "{$locale} is not a form language of the journal.");
            }
            $clean[$locale] = method_exists($plugin, 'purify') ? $plugin->purify((string) $html) : (string) $html;
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Replace the editorial team text for ' . implode(', ', array_keys($clean)) . '.', ['after' => $clean]);
        }
        app()->get('context')->edit($context, ['editorialHistory' => array_merge((array) $context->getData('editorialHistory'), $clean)], Application::get()->getRequest());
        return ['applied' => true, 'locales' => array_keys($clean)];
    }
}
