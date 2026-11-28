<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/CredentialTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CredentialTest
 *
 * @brief Tokens (entropy, format, what is stored and shown) and the state of a credential.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use APP\plugins\generic\ojsbrMcp\classes\security\Credential;
use APP\plugins\generic\ojsbrMcp\classes\security\CredentialRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(CredentialRepository::class)]
#[CoversClass(Credential::class)]
class CredentialTest extends PKPTestCase
{
    public function testTokensAreLongRandomAndRecognisable(): void
    {
        $tokens = [];
        for ($i = 0; $i < 200; $i++) {
            $token = CredentialRepository::generateToken();
            $this->assertMatchesRegularExpression('/^ojsmcp_[A-Za-z0-9_-]{43}$/', $token);
            $this->assertTrue(CredentialRepository::looksLikeToken($token));
            $tokens[] = $token;
        }
        $this->assertCount(200, array_unique($tokens), 'Tokens repeat.');
        // 43 base64url characters carry 256 bits.
        $this->assertSame(32, strlen(base64_decode(strtr(substr($tokens[0], 7), '-_', '+/') . '=')));
    }

    public function testOnlyAHashIsStoredAndTheHintDoesNotRevealTheToken(): void
    {
        $token = CredentialRepository::generateToken();
        $hash = CredentialRepository::hashToken($token);
        $this->assertSame(hash('sha256', $token), $hash);
        $this->assertStringNotContainsString(substr($token, 7), $hash);
        $hint = CredentialRepository::hintOf($token);
        $this->assertStringStartsWith('ojsmcp_' . substr($token, 7, 4), $hint);
        $this->assertStringEndsWith(substr($token, -4), $hint);
        $this->assertLessThan(20, mb_strlen($hint));
    }

    public function testMalformedTokensAreRejectedBeforeAnyQuery(): void
    {
        foreach (['', 'abc', 'ojsmcp_short', 'Bearer ojsmcp_' . str_repeat('a', 43), 'ojsmcp_' . str_repeat('a', 42) . '!', str_repeat('a', 50)] as $token) {
            $this->assertFalse(CredentialRepository::looksLikeToken($token), $token);
        }
    }

    protected function credential(array $overrides = []): Credential
    {
        $row = (object) ($overrides + [
            'credential_id' => 1, 'user_id' => 2, 'name' => 'Codex', 'token_hint' => 'ojsmcp_abcd…wxyz',
            'tools' => json_encode(['list_submissions', 'get_submission']), 'confirm_writes' => 1, 'expires_at' => null,
            'created_at' => '2026-11-01 00:00:00', 'created_by' => 2, 'last_used_at' => null, 'last_used_ip' => null,
            'revoked_at' => null, 'revoked_by' => null,
        ]);
        return Credential::fromRow($row, [1, '3']);
    }

    public function testCredentialScope(): void
    {
        $credential = $this->credential();
        $this->assertTrue($credential->isActive());
        $this->assertTrue($credential->allowsTool('list_submissions'));
        $this->assertFalse($credential->allowsTool('record_decision'));
        $this->assertTrue($credential->allowsContext(3));
        $this->assertFalse($credential->allowsContext(2));
        $this->assertSame('active', $credential->getStatus());
    }

    public function testRevokedAndExpiredCredentialsAreInactive(): void
    {
        $this->assertSame('revoked', $this->credential(['revoked_at' => '2026-11-02 00:00:00', 'revoked_by' => 1])->getStatus());
        $this->assertFalse($this->credential(['revoked_at' => '2026-11-02 00:00:00'])->isActive());
        $expired = $this->credential(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame('expired', $expired->getStatus());
        $this->assertFalse($expired->isActive());
        $this->assertTrue($this->credential(['expires_at' => date('Y-m-d H:i:s', time() + 3600)])->isActive());
    }

    public function testGarbageInTheToolsColumnGivesNoTools(): void
    {
        $this->assertSame([], $this->credential(['tools' => 'not json'])->tools);
        $this->assertSame(['a'], $this->credential(['tools' => json_encode(['a', 3, null])])->tools);
    }
}
