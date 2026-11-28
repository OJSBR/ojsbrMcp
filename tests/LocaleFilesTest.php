<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/LocaleFilesTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class LocaleFilesTest
 *
 * @brief Every locale has the keys of the English master, with the same variables, and every
 *  key the code and templates use exists.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PKP\tests\PKPTestCase;

#[CoversNothing]
class LocaleFilesTest extends PKPTestCase
{
    public const LOCALES = ['en', 'es', 'pt_BR'];
    public const PREFIX = 'plugins.generic.ojsbrMcp.';

    /** @return array<string, string> msgid => msgstr */
    public static function parse(string $file): array
    {
        $entries = [];
        $id = null;
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^msgid "(.*)"$/', $line, $m)) {
                $id = stripcslashes($m[1]);
            } elseif ($id !== null && preg_match('/^msgstr "(.*)"$/', $line, $m)) {
                if ($id !== '') {
                    $entries[$id] = stripcslashes($m[1]);
                }
                $id = null;
            }
        }
        return $entries;
    }

    protected function file(string $locale): array
    {
        return self::parse(dirname(__DIR__) . "/locale/{$locale}/locale.po");
    }

    public function testShipsTheseLocales(): void
    {
        $dirs = array_map('basename', glob(dirname(__DIR__) . '/locale/*', GLOB_ONLYDIR) ?: []);
        sort($dirs);
        $this->assertSame(self::LOCALES, $dirs);
    }

    public function testEveryLocaleHasTheKeysAndVariablesOfTheMaster(): void
    {
        $master = $this->file('en');
        foreach (self::LOCALES as $locale) {
            $entries = $this->file($locale);
            $this->assertSame(array_keys($master), array_keys($entries), "{$locale} keys differ from en.");
            foreach ($master as $key => $text) {
                $this->assertNotSame('', $entries[$key], "{$locale}: {$key} is empty.");
                preg_match_all('/\{\$(\w+)\}/', $text, $a);
                preg_match_all('/\{\$(\w+)\}/', $entries[$key], $b);
                sort($a[1]);
                sort($b[1]);
                $this->assertSame($a[1], $b[1], "{$locale}: {$key} has other variables than en.");
            }
        }
    }

    public function testEveryUsedKeyExists(): void
    {
        $master = $this->file('en');
        $root = dirname(__DIR__);
        $sources = array_merge(glob("{$root}/*.php"), glob("{$root}/classes/*/*.php"), glob("{$root}/templates/*.tpl"));
        foreach ($sources as $source) {
            preg_match_all('/plugins\.generic\.ojsbrMcp\.[A-Za-z0-9_.]*/', file_get_contents($source), $m);
            foreach (array_unique($m[0]) as $key) {
                if (str_ends_with($key, '.')) {
                    continue; // Built with a variable part, checked below.
                }
                $this->assertArrayHasKey($key, $master, basename($source) . " uses {$key}, missing from locale/en.");
            }
        }
        // Keys built from a variable part in the template.
        foreach (['credentials', 'create', 'audit', 'connect', 'settings'] as $tab) {
            $this->assertArrayHasKey(self::PREFIX . "tab.{$tab}", $master);
        }
        foreach (\APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry::CATEGORIES as $category) {
            $this->assertArrayHasKey(self::PREFIX . "category.{$category}", $master);
        }
        foreach (array_keys(\APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry::all()) as $tool) {
            $this->assertArrayHasKey(self::PREFIX . "tool.{$tool}", $master, "Title of {$tool} for the credential form.");
            $this->assertArrayHasKey(self::PREFIX . "tool.{$tool}.description", $master, "Description of {$tool} for the credential form.");
        }
        foreach (['success', 'preview', 'denied', 'invalid', 'error', 'unauthenticated', 'limited'] as $result) {
            $this->assertArrayHasKey(self::PREFIX . "result.{$result}", $master);
        }
        foreach (['active', 'revoked', 'expired'] as $status) {
            $this->assertArrayHasKey(self::PREFIX . "status.{$status}", $master);
        }
    }
}
