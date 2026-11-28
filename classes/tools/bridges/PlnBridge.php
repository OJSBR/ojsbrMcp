<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/PlnBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PlnBridge
 *
 * @brief pln (PKP Preservation Network): whether the journal is ready to preserve (terms,
 *  network accepting), its deposits with their state, and queueing a deposit again. Agreeing to
 *  the terms of use stays with a person, on the plugin's settings.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use Illuminate\Support\Facades\DB;

class PlnBridge extends Bridge
{
    public function folder(): string
    {
        return 'pln';
    }

    public function tools(): array
    {
        return [
            new ToolDefinition('preservation_status', 'Preservation (PKP PN)',
                'pln: whether the journal can preserve its content in the PKP Preservation Network (terms agreed, network accepting, ISSN) and its deposits with state, dates and errors.',
                'ojsbr', ['properties' => []], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->status($ctx)),
            new ToolDefinition('preservation_reset_deposit', 'Resend deposit',
                'pln: queue a deposit to be packaged and sent again (as the reset button of the status page).',
                'ojsbr', ['properties' => ['depositId' => ['type' => 'integer']], 'required' => ['depositId']], ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->reset($ctx), write: true),
        ];
    }

    public function status(ToolContext $ctx): array
    {
        $plugin = $this->plugin();
        $id = $ctx->context()->getId();
        return [
            'termsAgreed' => $plugin->termsAgreed($id),
            'networkAccepting' => (bool) $plugin->getSetting($id, 'pln_accepting'),
            'networkMessage' => $plugin->getSetting($id, 'pln_accepting_message'),
            'issn' => $ctx->context()->getData('onlineIssn') ?: $ctx->context()->getData('printIssn'),
            'objectType' => $plugin->getSetting($id, 'object_type'),
            'deposits' => DB::table('pln_deposits')->where('journal_id', $id)->orderByDesc('deposit_id')->limit(100)
                ->get(['deposit_id', 'uuid', 'status', 'staging_state', 'lockss_state', 'date_status', 'date_preserved', 'export_deposit_error'])->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function reset(ToolContext $ctx): array
    {
        $repo = $this->requireClass('APP\\plugins\\generic\\pln\\classes\\deposit\\Repository');
        $deposit = $repo::instance()->get($ctx->requireInt('depositId'), $ctx->context()->getId());
        if (!$deposit) {
            throw ToolError::notFound('Deposit');
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Queue deposit {$deposit->getId()} to be sent again.", []);
        }
        $deposit->setNewStatus();
        $repo::instance()->edit($deposit);
        return ['applied' => true, 'depositId' => $deposit->getId()];
    }
}
