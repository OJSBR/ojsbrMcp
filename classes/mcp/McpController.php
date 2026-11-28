<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/mcp/McpController.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class McpController
 *
 * @brief The MCP endpoint (Streamable HTTP transport, JSON responses, stateless):
 *  - [index.php]/index/api/v1/mcp      every journal of the credential
 *  - [index.php]/{journal}/api/v1/mcp  that journal only
 *
 *  The endpoint authenticates with the plugin's own credentials, so its routes carry none of the
 *  core's API middleware (has.user would read the Bearer token as an OJS API key). Each call is
 *  authorised by the session the server builds from the credential, at every request.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\mcp;

use APP\plugins\generic\ojsbrMcp\OjsbrMcpPlugin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\config\Config;
use PKP\core\PKPSessionGuard;

class McpController extends PKPBaseController
{
    public const HANDLER_PATH = 'mcp';

    /**
     * Values the core code reads with $request->getUserVar() while a tool runs (e.g. skipEmail,
     * template and personalMessage when EditorAction::addReviewer() sends the request email).
     * The router asks the API controller first, so these take the place of a form's fields.
     */
    public static array $requestVars = [];

    public function __construct(protected OjsbrMcpPlugin $plugin, protected bool $siteWide)
    {
        $this->_enforceRestrictedSite = false;
    }

    public function getHandlerPath(): string
    {
        return self::HANDLER_PATH;
    }

    public function isSiteWide(): bool
    {
        return $this->siteWide;
    }

    public function getRouteGroupMiddleware(): array
    {
        return [];
    }

    public function getGroupRoutes(): void
    {
        Route::post('', $this->post(...))->name('ojsbrMcp.post');
        Route::get('', $this->notAllowed(...))->name('ojsbrMcp.get');
        Route::delete('', $this->notAllowed(...))->name('ojsbrMcp.delete');
    }

    /**
     * Authentication and authorisation are the plugin's, at each call (McpServer). Restricted-site
     * and role policies of the core do not apply to an agent's token.
     */
    public function authorize(PKPRequest $request, array &$args, array $roleAssignments): bool
    {
        return true;
    }

    public function getParameter(string $parameterName, mixed $default = null): mixed
    {
        if (array_key_exists($parameterName, self::$requestVars)) {
            return self::$requestVars[$parameterName];
        }
        return parent::getParameter($parameterName, $default);
    }

    public function post(Request $illuminateRequest): JsonResponse|Response|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $this->dropSession($illuminateRequest);
        $server = new McpServer($this->plugin, $this->getRequest()->getContext());
        return $server->handle($illuminateRequest);
    }

    /**
     * Agents authenticate with a token at every request, so no session is kept. OJS starts and
     * stores a session for every request before plugins run: a session created by this request
     * (no session cookie came with it) is deleted, and sessions are disabled for the rest of the
     * request so that it is not stored again at shutdown. A session that came with a cookie
     * (someone calling from a logged-in browser) is left as it is.
     */
    protected function dropSession(Request $illuminateRequest): void
    {
        if (PKPSessionGuard::isSessionDisable()) {
            return;
        }
        try {
            if (!$illuminateRequest->cookies->has((string) Config::getVar('general', 'session_cookie_name'))) {
                $session = $this->getRequest()->getSessionGuard()->getSession();
                $session->getHandler()->destroy($session->getId());
            }
        } catch (\Throwable $e) {
            error_log('ojsbrMcp: could not discard the session of an agent request: ' . $e->getMessage());
        }
        PKPSessionGuard::disableSession();
    }

    /** No server-sent event stream and no sessions: GET and DELETE are not offered (spec: 405). */
    public function notAllowed(Request $illuminateRequest): Response
    {
        $this->dropSession($illuminateRequest);
        return response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
    }
}
