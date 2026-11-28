<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/BridgeTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BridgeTest
 *
 * @brief The bridges to OJSBR plugins: every tool names its plugin, lives in the OJSBR category,
 *  is for editorial roles; documented settings never include secrets; secrets are hidden in any
 *  plugin setting, also inside JSON.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use APP\plugins\generic\ojsbrMcp\classes\tools\bridges\BridgeRegistry;
use APP\plugins\generic\ojsbrMcp\classes\tools\bridges\DocumentedSettings;
use APP\plugins\generic\ojsbrMcp\classes\tools\PluginTools;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(BridgeRegistry::class)]
#[CoversClass(PluginTools::class)]
class BridgeTest extends PKPTestCase
{
    public function testBridgeToolsNameTheirPlugin(): void
    {
        $bridges = BridgeRegistry::bridges();
        $this->assertGreaterThanOrEqual(25, count($bridges));
        foreach (BridgeRegistry::definitions() as $tool) {
            $this->assertNotNull($tool->plugin, $tool->name);
            $this->assertSame('ojsbr', $tool->category, $tool->name);
            $this->assertArrayHasKey(strtolower($tool->plugin), $bridges, $tool->name);
            $this->assertSame($tool->plugin, ToolRegistry::get($tool->name)?->plugin, "{$tool->name} is registered.");
        }
    }

    public function testDocumentedSettingsHoldNoSecret(): void
    {
        foreach (DocumentedSettings::all() as $folder => $data) {
            foreach (array_keys($data['settings']) as $key) {
                $this->assertFalse(PluginTools::isSecret($key), "{$folder}.{$key}");
            }
        }
        foreach (BridgeRegistry::bridges() as $bridge) {
            foreach (array_keys($bridge->settings()) as $key) {
                $this->assertFalse(PluginTools::isSecret($key), "{$bridge->folder()}.{$key}");
            }
        }
    }

    public function testSecretsAreHiddenAlsoInsideJson(): void
    {
        $this->assertSame('••• (hidden)', PluginTools::redact('password', 'x'));
        $this->assertSame('••• (hidden)', PluginTools::redact('ojsbrServices.token', 'abc'));
        $redacted = PluginTools::redact('settings', json_encode(['provider' => 'all', 'crossrefPwd' => 'secret', 'scopusKey' => 'k']));
        $this->assertSame(['provider' => 'all', 'crossrefPwd' => '••• (hidden)', 'scopusKey' => '••• (hidden)'], $redacted);
        $this->assertTrue(PluginTools::holdsSecret(json_encode(['crossrefUser' => 'u', 'crossrefPwd' => 'p'])));
        $this->assertFalse(PluginTools::holdsSecret(['titleLocales' => ['en']]));
        $this->assertSame('free text', PluginTools::redact('message', 'free text'));
    }
}
