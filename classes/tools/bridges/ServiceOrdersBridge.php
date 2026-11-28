<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ServiceOrdersBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ServiceOrdersBridge
 *
 * @brief ojsbrServices: OJSBR service orders (JATS XML markup) of the journal: the orders
 *  recorded per submission, refreshing one from the OJSBR connector (signed answers), and
 *  creating an order, with the plugin's own payload and upload code. Creating an order may be
 *  billed: it always needs confirmation.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use ReflectionMethod;

class ServiceOrdersBridge extends Bridge
{
    public function folder(): string
    {
        return 'ojsbrServices';
    }

    public function tools(): array
    {
        return [
            new ToolDefinition('service_orders_list', 'OJSBR service orders',
                'ojsbrServices: the OJSBR service orders (JATS XML markup) of the journal\'s submissions as last recorded: order number, production and payment situation, missing credit, upload errors, galleys applied; and whether the connector is configured.',
                'ojsbr', ['properties' => []], ToolRegistry::DECIDERS, fn (ToolContext $ctx, array $a) => $this->list($ctx)),
            new ToolDefinition('service_order_get', 'Refresh service order',
                'ojsbrServices: ask the OJSBR connector for an order (signed answer) and update what is recorded for its submissions.',
                'ojsbr', ['properties' => ['numero' => ['type' => 'string', 'description' => 'Order number.']], 'required' => ['numero']], ToolRegistry::DECIDERS, fn (ToolContext $ctx, array $a) => $this->get($ctx)),
            new ToolDefinition('service_order_create', 'Create service order',
                'ojsbrServices: create an OJSBR service order (JATS XML markup) for submissions, sending their files, as the plugin\'s page does. The order may be billed.',
                'ojsbr', ['properties' => ['submissionIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]], 'required' => ['submissionIds']], ToolRegistry::DECIDERS, fn (ToolContext $ctx, array $a) => $this->create($ctx), write: true, destructive: true),
        ];
    }

    protected function configured(ToolContext $ctx): bool
    {
        $plugin = $this->plugin();
        $id = $ctx->context()->getId();
        return $plugin->getConnectorUrl($id) !== '' && $plugin->getPluginToken($id) !== '';
    }

    public function list(ToolContext $ctx): array
    {
        $plugin = $this->plugin();
        $items = [];
        foreach ($plugin->getOsRefs($ctx->context()->getId()) as $submissionId => $ref) {
            $submission = Repo::submission()->get((int) $submissionId);
            $items[] = ['submissionId' => (int) $submissionId, 'title' => $submission ? Formatter::localized($submission->getCurrentPublication()?->getData('title'), $submission->getData('locale')) : null] + (array) $ref;
        }
        return ['connectorConfigured' => $this->configured($ctx), 'orders' => $items];
    }

    protected function handler(): object
    {
        $class = $this->requireClass('APP\\plugins\\generic\\ojsbrServices\\pages\\OjsbrEditorHandler');
        return new $class($this->plugin());
    }

    public function get(ToolContext $ctx): array
    {
        if (!$this->configured($ctx)) {
            throw ToolError::invalid('not_configured', 'The OJSBR connector is not configured for this journal.');
        }
        $numero = trim($ctx->requireString('numero'));
        $plugin = $this->plugin();
        $response = $plugin->callConnector($ctx->context()->getId(), 'GET', '/plugin/v1/ordens/' . rawurlencode($numero));
        if (empty($response['signed']) || !is_array($response['json'])) {
            throw new ToolError('connector_failed', 'The connector did not answer with a signed order (HTTP ' . (int) ($response['status'] ?? 0) . ').');
        }
        (new ReflectionMethod($this->handler(), 'persistOsFromPayload'))->invoke($this->handler(), $ctx->context()->getId(), $response['json'], $numero, 'mcp');
        return ['order' => $response['json']];
    }

    public function create(ToolContext $ctx): array
    {
        if (!$this->configured($ctx)) {
            throw ToolError::invalid('not_configured', 'The OJSBR connector is not configured for this journal.');
        }
        $context = $ctx->context();
        $ids = [];
        foreach ($ctx->intList('submissionIds') as $id) {
            $ids[] = $ctx->session->requireSubmission($context, $id)->getId();
        }
        $handler = $this->handler();
        $built = (new ReflectionMethod($handler, 'buildCreatePayload'))->invoke($handler, Application::get()->getRequest(), $ids);
        if (!$ctx->confirmed()) {
            return $ctx->preview('Create an OJSBR service order (JATS XML markup) for ' . count($ids) . ' submission(s). The order may be billed.', ['order' => $built['json'], 'files' => array_map(fn ($files) => count($files), $built['uploads'] ?? [])]);
        }
        $plugin = $this->plugin();
        $contextId = $context->getId();
        $response = $plugin->callConnector($contextId, 'POST', '/plugin/v1/ordens', $built['json']);
        if (empty($response['signed']) || ($response['status'] ?? 0) < 200 || ($response['status'] ?? 0) >= 300 || empty($response['json']['numero'])) {
            throw new ToolError('connector_failed', 'The connector refused the order (HTTP ' . (int) ($response['status'] ?? 0) . ').');
        }
        $numero = (string) $response['json']['numero'];
        $persist = new ReflectionMethod($handler, 'persistOsFromPayload');
        $uploadErrors = [];
        foreach ($built['uploads'] as $submissionId => $files) {
            $path = '/plugin/v1/ordens/' . rawurlencode($numero) . '/itens/' . rawurlencode((string) $submissionId) . '/arquivos';
            foreach ($files as $file) {
                $upload = $plugin->callConnector($contextId, 'POST', $path, null, [$file]);
                if (empty($upload['signed']) || ($upload['status'] ?? 0) >= 400) {
                    $uploadErrors[] = (int) $submissionId;
                    break;
                }
            }
            $ctx->progress(count($uploadErrors), count($built['uploads']), "Files of submission {$submissionId} sent");
            $plugin->persistOsRef($contextId, (string) $submissionId, ['numero' => $numero, 'origem' => 'mcp', 'uploadErro' => in_array((int) $submissionId, $uploadErrors, true)]);
        }
        $fresh = $plugin->callConnector($contextId, 'GET', '/plugin/v1/ordens/' . rawurlencode($numero));
        $persist->invoke($handler, $contextId, (!empty($fresh['signed']) && is_array($fresh['json'])) ? $fresh['json'] : $response['json'], $numero, 'mcp');
        return ['applied' => true, 'numero' => $numero, 'uploadErrors' => $uploadErrors, 'creditoFaltante' => $response['json']['creditoFaltante'] ?? null];
    }
}
