<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/PaymentTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PaymentTools
 *
 * @brief Payments: the fees and the payment settings of the journal (managers), the completed
 *  payments, and the publication fee of a submission (paid, waived or unpaid), with the same
 *  steps as the core's endpoint behind the workflow's payment form
 *  (BackendSubmissionsController::payment).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\payment\ojs\OJSCompletedPaymentDAO;
use APP\payment\ojs\OJSPaymentManager;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use PKP\db\DAOResultFactory;
use PKP\db\DAORegistry;
use PKP\db\DBResultRange;
use PKP\security\Role;
use PKP\services\interfaces\EntityWriteInterface;
use PKP\stageAssignment\StageAssignment;

class PaymentTools
{
    public const FEES = ['publicationFee', 'purchaseArticleFee', 'purchaseIssueFee', 'membershipFee'];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $fees = [];
        foreach (self::FEES as $fee) {
            $fees[$fee] = ['type' => 'number', 'minimum' => 0, 'description' => '0 turns the fee off.'];
        }
        return [
            new ToolDefinition(
                'get_payment_settings',
                'Payment settings',
                'Whether payments are on, the currency, each fee (publication, article and issue purchase, membership) and the payment method plugin configured.',
                'payments',
                ['properties' => []],
                ToolRegistry::MANAGERS,
                self::getSettings(...),
            ),
            new ToolDefinition(
                'update_payment_settings',
                'Change payment settings',
                'Turn payments on or off, change the currency (ISO 4217) and the fees.',
                'payments',
                ['properties' => ['paymentsEnabled' => ['type' => 'boolean'], 'currency' => ['type' => 'string'], 'paymentPluginName' => ['type' => 'string', 'description' => 'Payment method plugin, e.g. ManualPayment or PaypalPayment (get_payment_settings lists them).']] + $fees],
                ToolRegistry::MANAGERS,
                self::updateSettings(...),
                write: true,
            ),
            new ToolDefinition(
                'list_payments',
                'List payments',
                'Completed payments of the journal, newest first: type, amount, currency, who paid, what for (submission, issue...), date and payment method.',
                'payments',
                ['properties' => [
                    'submissionId' => ['type' => 'integer', 'description' => 'Only payments of this submission.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ]],
                ToolRegistry::MANAGERS,
                self::listPayments(...),
            ),
            new ToolDefinition(
                'set_publication_fee_status',
                'Publication fee',
                'Record the publication fee of a submission as paid, waived or unpaid (as the Payment tab of the workflow). Needs the publication fee to be on.',
                'payments',
                ['properties' => ['submissionId' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['paid', 'waived', 'unpaid']]], 'required' => ['submissionId', 'status']],
                ToolRegistry::EDITORS,
                self::setPublicationFee(...),
                write: true,
            ),
        ];
    }

    protected static function manager(): OJSPaymentManager
    {
        return Application::get()->getPaymentManager(Application::get()->getRequest()->getContext());
    }

    public static function getSettings(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $manager = self::manager();
        $plugin = $manager->getPaymentPlugin();
        $out = [
            'paymentsEnabled' => (bool) $context->getData('paymentsEnabled'),
            'currency' => $context->getData('currency'),
            'paymentMethod' => $plugin?->getDisplayName(),
            'paymentMethodConfigured' => (bool) $manager->isConfigured(),
            'paymentMethods' => array_keys(\PKP\plugins\PluginRegistry::loadCategory('paymethod')),
        ];
        foreach (self::FEES as $fee) {
            $out[$fee] = (float) $context->getData($fee);
        }
        return $out;
    }

    public static function updateSettings(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $params = [];
        if (array_key_exists('paymentsEnabled', $args)) {
            $params['paymentsEnabled'] = $ctx->boolArg('paymentsEnabled');
        }
        if (array_key_exists('paymentPluginName', $args)) {
            $available = array_keys(\PKP\plugins\PluginRegistry::loadCategory('paymethod'));
            if (!in_array($args['paymentPluginName'], $available, true)) {
                throw ToolError::invalid('invalid_argument', '"paymentPluginName" must be one of: ' . implode(', ', $available) . '.');
            }
            $params['paymentPluginName'] = (string) $args['paymentPluginName'];
        }
        if (array_key_exists('currency', $args)) {
            $params['currency'] = strtoupper(trim((string) $args['currency']));
        }
        foreach (self::FEES as $fee) {
            if (array_key_exists($fee, $args)) {
                if (!is_numeric($args[$fee]) || $args[$fee] < 0) {
                    throw ToolError::invalid('invalid_argument', "\"{$fee}\" must be a number, 0 or more.");
                }
                $params[$fee] = (float) $args[$fee];
            }
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one setting to change.');
        }
        $service = app()->get('context');
        $errors = $service->validate(EntityWriteInterface::VALIDATE_ACTION_EDIT, $params, $context->getSupportedFormLocales(), $context->getPrimaryLocale());
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the settings: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        foreach ($params as $key => $value) {
            $changes[$key] = ['before' => $context->getData($key), 'after' => $value];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the payment settings.', ['changes' => $changes]);
        }
        $service->edit($context, $params, Application::get()->getRequest());
        return ['applied' => true, 'changed' => array_keys($changes)];
    }

    public static function listPayments(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        /** @var OJSCompletedPaymentDAO $dao */
        $dao = DAORegistry::getDAO('OJSCompletedPaymentDAO');
        $manager = self::manager();
        $count = min(100, max(1, $ctx->intArg('count', 30)));
        $offset = max(0, $ctx->intArg('offset', 0));
        if ($submissionId = $ctx->intArg('submissionId')) {
            $ctx->submissionId = $submissionId;
            $ctx->session->requireSubmission($context, $submissionId);
            $payments = array_filter($dao->getByContextId($context->getId()), fn ($p) => (int) $p->getAssocId() === $submissionId
                && in_array((int) $p->getType(), [OJSPaymentManager::PAYMENT_TYPE_PUBLICATION, OJSPaymentManager::PAYMENT_TYPE_PURCHASE_ARTICLE], true));
        } else {
            $payments = $dao->getByContextId($context->getId());
        }
        $total = count($payments);
        $items = [];
        foreach (array_slice($payments, $offset, $count) as $payment) {
            $user = $payment->getUserId() ? Repo::user()->get((int) $payment->getUserId(), true) : null;
            $items[] = array_filter([
                'paymentId' => $payment->getId(),
                'type' => $manager->getPaymentName($payment),
                'typeId' => (int) $payment->getType(),
                'amount' => (float) $payment->getAmount(),
                'currency' => $payment->getCurrencyCode() ?: null,
                'waived' => !$payment->getAmount(),
                'user' => $user?->getFullName(),
                'userId' => $payment->getUserId(),
                'assocId' => $payment->getAssocId(),
                'date' => $payment->getTimestamp(),
                'method' => $payment->getPayMethodPluginName() ?: null,
            ], fn ($v) => $v !== null);
        }
        return ['itemsMax' => $total, 'items' => $items];
    }

    public static function setPublicationFee(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $manager = self::manager();
        if (!$manager->publicationEnabled()) {
            throw ToolError::invalid('publication_fee_off', 'The publication fee is not on in this journal (payments off or fee 0).');
        }
        $status = (string) $ctx->arg('status');
        if (!in_array($status, ['paid', 'waived', 'unpaid'], true)) {
            throw ToolError::invalid('invalid_argument', '"status" must be paid, waived or unpaid.');
        }
        /** @var OJSCompletedPaymentDAO $dao */
        $dao = DAORegistry::getDAO('OJSCompletedPaymentDAO');
        $current = $dao->getByAssoc(null, OJSPaymentManager::PAYMENT_TYPE_PUBLICATION, $submission->getId());
        $before = $current ? ($current->getAmount() ? 'paid' : 'waived') : 'unpaid';
        $plan = ['before' => $before, 'after' => $status, 'fee' => (float) $context->getData('publicationFee'), 'currency' => $context->getData('currency')];
        if ($before === $status) {
            throw ToolError::invalid('nothing_to_change', "The publication fee is already {$status}.");
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Record the publication fee of submission {$submission->getId()} as {$status}.", $plan);
        }
        $request = Application::get()->getRequest();
        if ($current) {
            $dao->deleteById($current->getId());
        }
        if ($status === 'waived') {
            $queued = $manager->createQueuedPayment($request, OJSPaymentManager::PAYMENT_TYPE_PUBLICATION, $ctx->session->user->getId(), $submission->getId(), 0, '');
            $manager->queuePayment($queued);
            $manager->fulfillQueuedPayment($request, $queued, 'ManualPayment');
        } elseif ($status === 'paid') {
            $submitter = StageAssignment::withSubmissionIds([$submission->getId()])->withRoleIds([Role::ROLE_ID_AUTHOR])->first();
            $queued = $manager->createQueuedPayment($request, OJSPaymentManager::PAYMENT_TYPE_PUBLICATION, $submitter?->userId ?? $ctx->session->user->getId(), $submission->getId(), $context->getData('publicationFee'), $context->getData('currency'));
            $manager->queuePayment($queued);
            $manager->fulfillQueuedPayment($request, $queued, 'Waiver');
        }
        return ['applied' => true] + $plan;
    }
}
