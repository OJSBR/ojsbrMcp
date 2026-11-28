<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/SitemapBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SitemapBridge
 *
 * @brief ojsbrSitemap: whether the journal's sitemap is up to date per language, and
 *  regenerating it now (as the plugin's scheduled task does).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class SitemapBridge extends Bridge
{
    public function folder(): string
    {
        return 'ojsbrSitemap';
    }

    public function tools(): array
    {
        return [new ToolDefinition('sitemap', 'Sitemap',
            'ojsbrSitemap: whether the sitemap of each language is up to date and how many addresses it lists; regenerate=true rebuilds it now.',
            'ojsbr', ['properties' => ['regenerate' => ['type' => 'boolean']]], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->run($ctx), write: true)];
    }

    public function run(ToolContext $ctx): array
    {
        $plugin = $this->plugin();
        $journal = $ctx->context();
        $cache = $plugin->getCache();
        $locales = $journal->getSupportedLocales();
        $signature = $plugin->getSignature($journal);
        if ($ctx->boolArg('regenerate')) {
            if (!$ctx->confirmed()) {
                return $ctx->preview('Regenerate the sitemap of the journal for ' . implode(', ', $locales) . '.', []);
            }
            $cache->clear($journal->getId());
            foreach ($locales as $i => $locale) {
                $cache->store($journal->getId(), $locale, $plugin->generateSitemap($journal, $locale));
                $ctx->progress($i + 1, count($locales), "Sitemap {$locale}");
            }
            $cache->storeState($journal->getId(), $signature);
        }
        $status = [];
        foreach ($locales as $locale) {
            $xml = $cache->fresh($journal->getId(), $locale);
            $status[$locale] = ['cached' => $xml !== null, 'urls' => $xml ? substr_count($xml, '<loc>') : null];
        }
        return ['applied' => $ctx->boolArg('regenerate') ?: null, 'stale' => $cache->isStale($journal->getId(), $locales, $signature), 'locales' => $status];
    }
}
