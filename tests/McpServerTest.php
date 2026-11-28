<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/McpServerTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class McpServerTest
 *
 * @brief Where the server finds the token of a request.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use APP\plugins\generic\ojsbrMcp\classes\mcp\McpServer;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(McpServer::class)]
class McpServerTest extends PKPTestCase
{
    protected function request(array $headers): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return Request::create('/index.php/index/api/v1/mcp', 'POST', [], [], [], $server);
    }

    public function testBearerToken(): void
    {
        $this->assertSame('abc', McpServer::tokenOf($this->request(['Authorization' => 'Bearer abc'])));
        $this->assertSame('abc', McpServer::tokenOf($this->request(['Authorization' => 'bearer abc'])));
        $this->assertSame('abc', McpServer::tokenOf($this->request(['Authorization' => 'Basic Zm9vOmJhcg==, Bearer abc'])));
    }

    public function testFallbackHeaderAndMissingToken(): void
    {
        $this->assertSame('xyz', McpServer::tokenOf($this->request(['X-MCP-Token' => 'xyz'])));
        $this->assertNull(McpServer::tokenOf($this->request(['Authorization' => 'Basic Zm9vOmJhcg=='])));
        $this->assertNull(McpServer::tokenOf($this->request([])));
    }

    public function testEventStreamIsChosenFromTheAcceptHeader(): void
    {
        $this->assertTrue(McpServer::acceptsEventStream($this->request(['Accept' => 'application/json, text/event-stream'])));
        $this->assertFalse(McpServer::acceptsEventStream($this->request(['Accept' => 'application/json'])));
        $this->assertFalse(McpServer::acceptsEventStream($this->request([])));
    }

    public function testSupportedProtocolVersionsAreNewestFirst(): void
    {
        $versions = McpServer::PROTOCOL_VERSIONS;
        $sorted = $versions;
        rsort($sorted);
        $this->assertSame($sorted, $versions);
        $this->assertContains('2025-06-18', $versions);
        $this->assertContains('2025-03-26', $versions);
    }
}
