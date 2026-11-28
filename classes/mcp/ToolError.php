<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/mcp/ToolError.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ToolError
 *
 * @brief A tool call that cannot go on: refused access (denied), bad arguments (invalid) or a
 *  failure (error). The message goes back to the agent and into the audit log, so it never holds
 *  editorial content.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\mcp;

use APP\plugins\generic\ojsbrMcp\classes\security\AuditLog;
use RuntimeException;

class ToolError extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        string $message,
        public string $result = AuditLog::RESULT_ERROR,
        public array $data = [],
    ) {
        parent::__construct($message);
    }

    public static function denied(string $code, string $message): self
    {
        return new self($code, $message, AuditLog::RESULT_DENIED);
    }

    public static function invalid(string $code, string $message, array $data = []): self
    {
        return new self($code, $message, AuditLog::RESULT_INVALID, $data);
    }

    public static function notFound(string $what): self
    {
        // The same answer for "does not exist" and "exists but not for you": nothing leaks.
        return new self('not_found', "{$what} not found or not accessible with this credential.", AuditLog::RESULT_DENIED);
    }
}
