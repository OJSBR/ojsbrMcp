<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/mcp/ToolContext.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ToolContext
 *
 * @brief Everything one tool call works with: the session (what the credential and the account
 *  may do), the journal of the call, the arguments, and what goes into the audit entry.
 *
 *  While the tool runs, the request is made to look like a request of the bound account to the
 *  journal of the call: the account is the request's user (so OJS records it as the editor,
 *  sender or author of what the tool does) and the journal is the router's context (so the core
 *  code that reads $request->getContext() works on the right journal).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\mcp;

use APP\core\Application;
use APP\plugins\generic\ojsbrMcp\classes\security\AgentSession;
use APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\core\Registry;

class ToolContext
{
    public ?Context $context = null;

    /** Submission the call is about, for the audit entry. */
    public ?int $submissionId = null;

    /** Values core code reads through $request->getUserVar() while the tool runs. */
    public array $requestVars = [];

    /** Sends a progress notification to the client while the tool runs (SSE responses only). */
    public ?\Closure $progressSink = null;

    public function __construct(
        public readonly AgentSession $session,
        public readonly ToolDefinition $tool,
        public readonly array $args,
        public readonly OjsbrMcpPlugin $plugin,
    ) {
    }

    public function arg(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->args) && $this->args[$name] !== null ? $this->args[$name] : $default;
    }

    public function intArg(string $name, ?int $default = null): ?int
    {
        $value = $this->arg($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_numeric($value)) {
            throw ToolError::invalid('invalid_argument', "\"{$name}\" must be an integer.");
        }
        return (int) $value;
    }

    public function requireInt(string $name): int
    {
        $value = $this->intArg($name);
        if ($value === null) {
            throw ToolError::invalid('missing_argument', "\"{$name}\" is required.");
        }
        return $value;
    }

    public function requireString(string $name): string
    {
        $value = $this->arg($name);
        if (!is_string($value) || trim($value) === '') {
            throw ToolError::invalid('missing_argument', "\"{$name}\" is required.");
        }
        return $value;
    }

    /** @return int[] */
    public function intList(string $name): array
    {
        $value = $this->arg($name, []);
        if (!is_array($value)) {
            $value = [$value];
        }
        return array_values(array_unique(array_map(intval(...), array_filter($value, is_numeric(...)))));
    }

    public function boolArg(string $name, bool $default = false): bool
    {
        $value = $this->arg($name);
        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Report progress of a long tool. On a streamed (SSE) response with a progressToken this
     * reaches the client at once as notifications/progress; otherwise it is ignored.
     */
    public function progress(float $done, ?float $total = null, ?string $message = null): void
    {
        if ($this->progressSink) {
            ($this->progressSink)($done, $total, $message);
        }
    }

    /** The journal of the call (resolved once). */
    public function context(): Context
    {
        return $this->context ??= $this->session->resolveContext($this->arg('journal'));
    }

    /** A submission of the journal the account can open; recorded for the audit entry. */
    public function submission(string $argName = 'submissionId'): Submission
    {
        $submissionId = $this->requireInt($argName);
        $this->submissionId = $submissionId;
        return $this->session->requireSubmission($this->context(), $submissionId);
    }

    /** Write tools apply only on the confirmed call, unless the credential skips the preview. */
    public function confirmed(): bool
    {
        return !$this->session->credential->confirmWrites || $this->boolArg('confirm');
    }

    /** What a write tool returns when the call is not confirmed. */
    public function preview(string $summary, array $plan = []): array
    {
        return [
            'preview' => true,
            'applied' => false,
            'summary' => $summary,
            'plan' => $plan,
            'next' => 'Nothing was changed. Show this to the person; if they approve, call ' . $this->tool->name . ' again with the same arguments and confirm=true.',
        ];
    }

    /**
     * Run code as the bound account, inside the journal of the call.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function asAgent(callable $callback): mixed
    {
        $request = Application::get()->getRequest();
        $router = $request->getRouter();
        $previousContext = $router->_context;
        $previousUser = Registry::get('user', true, null);

        $router->_context = $this->context;
        Registry::set('user', $this->session->user);
        McpController::$requestVars = $this->requestVars;
        try {
            return $callback();
        } finally {
            McpController::$requestVars = [];
            $router->_context = $previousContext;
            Registry::set('user', $previousUser);
        }
    }
}
