<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/PluginTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PluginTest
 *
 * @brief The plugin classes compiled against the PKP classes of the installation: an override
 *  whose signature differs from its parent is a fatal error that php -l does not catch.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PKP\tests\PKPTestCase;
use ReflectionClass;
use ReflectionNamedType;

#[CoversNothing]
class PluginTest extends PKPTestCase
{
    /** @return string[] */
    protected function classes(): array
    {
        return [
            \APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin::class,
            \APP\plugins\generic\ojsbrMcp\classes\mcp\McpController::class,
            \APP\plugins\generic\ojsbrMcp\classes\pages\McpAccessHandler::class,
            \APP\plugins\generic\ojsbrMcp\classes\migration\SchemaMigration::class,
            \APP\plugins\generic\ojsbrMcp\classes\tools\StageMailer::class,
        ];
    }

    public function testEveryClassLoadsAgainstThisPkpVersion(): void
    {
        foreach ($this->classes() as $class) {
            $this->assertTrue(class_exists($class), "{$class} does not load.");
        }
        foreach (glob(dirname(__DIR__) . '/classes/*/*.php') as $file) {
            $class = 'APP\\plugins\\generic\\ojsbrMcp\\classes\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
            $this->assertTrue(class_exists($class) || interface_exists($class), "{$class} does not load.");
        }
    }

    public function testOverriddenMethodsDeclareCompatibleReturnTypes(): void
    {
        foreach ($this->classes() as $class) {
            $reflection = new ReflectionClass($class);
            $parent = $reflection->getParentClass();
            if (!$parent) {
                continue;
            }
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $reflection->getName() || !$parent->hasMethod($method->getName())) {
                    continue;
                }
                $parentType = $parent->getMethod($method->getName())->getReturnType();
                $type = $method->getReturnType();
                if ($parentType instanceof ReflectionNamedType && $parentType->getName() !== 'mixed') {
                    $this->assertNotNull($type, "{$class}::{$method->getName()}() must declare the return type of its parent.");
                }
            }
        }
    }

    public function testMinimumOjsVersion(): void
    {
        $plugin = \APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin::class;
        $this->assertFalse($plugin::supportsOjsVersion('3.5.0.5'));
        $this->assertFalse($plugin::supportsOjsVersion('3.4.0.9'));
        $this->assertTrue($plugin::supportsOjsVersion($plugin::MIN_OJS_VERSION));
        $this->assertTrue($plugin::supportsOjsVersion('3.5.0.7'));
        $this->assertTrue($plugin::supportsOjsVersion('3.5.1.0'));
        // The installation the tests run on is a certified one.
        $this->assertTrue($plugin::ojsSupported(), 'Tests run on OJS ' . $plugin::ojsVersion() . ', older than ' . $plugin::MIN_OJS_VERSION . '.');
    }
}
