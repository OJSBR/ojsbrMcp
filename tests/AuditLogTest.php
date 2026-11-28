<?php

/**
 * @file plugins/generic/ojsbrMcp/tests/AuditLogTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuditLogTest
 *
 * @brief What goes into an audit entry: identifiers and options only, never tokens or content.
 */

namespace APP\plugins\generic\ojsbrMcp\tests;

use APP\plugins\generic\ojsbrMcp\classes\security\AuditLog;
use APP\plugins\generic\ojsbrMcp\classes\security\CredentialRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(AuditLog::class)]
class AuditLogTest extends PKPTestCase
{
    public function testDetailsKeepIdentifiersAndDropContent(): void
    {
        $details = AuditLog::safeDetails([
            'journal' => 'jornala',
            'submissionId' => 12,
            'decision' => 'accept',
            'confirm' => true,
            'fileIds' => [1, 2],
            'promoteFileIds' => [3],
            'title' => ['en' => 'A secret title'],
            'abstract' => ['en' => 'Content'],
            'message' => '<p>Dear author</p>',
            'body' => 'Email body',
            'subject' => 'Subject',
            'contentBase64' => base64_encode('file'),
            'emails' => ['notifyAuthors' => ['body' => 'x']],
            'search' => 'name of a person',
        ]);
        $this->assertSame(['journal' => 'jornala', 'submissionId' => 12, 'decision' => 'accept', 'confirm' => true], $details);
    }

    public function testTokensAreRedactedFromFreeText(): void
    {
        $token = CredentialRepository::generateToken();
        $text = AuditLog::redact("client sent {$token} by mistake");
        $this->assertStringNotContainsString(substr($token, 7), $text);
        $this->assertStringContainsString('ojsmcp_[redacted]', $text);
        $this->assertSame(['journal' => 'ojsmcp_[redacted]'], AuditLog::safeDetails(['journal' => $token]));
    }

    public function testLongValuesAreCut(): void
    {
        $details = AuditLog::safeDetails(['locale' => str_repeat('x', 500), 'fields' => array_merge(range(1, 80), [str_repeat('y', 200)])]);
        $this->assertSame(64, mb_strlen($details['locale']));
        $this->assertCount(50, $details['fields']);
    }
}
