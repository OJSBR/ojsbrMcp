<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/DoiTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DoiTools
 *
 * @brief DOIs of articles, for managers, with the steps of the core's DOI endpoint
 *  (PKPDoiController): the state of each DOI, assigning DOIs, depositing with the registration
 *  agency configured for the journal (Crossref, DataCite...; a queued job, as in the DOI
 *  manager), and marking DOIs registered, unregistered or stale.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\doi\Doi;
use PKP\doi\exceptions\DoiException;
use PKP\jobs\doi\DepositSubmission;

class DoiTools
{
    public const STATUSES = [
        Doi::STATUS_UNREGISTERED => 'unregistered',
        Doi::STATUS_SUBMITTED => 'submitted',
        Doi::STATUS_REGISTERED => 'registered',
        Doi::STATUS_ERROR => 'error',
        Doi::STATUS_STALE => 'stale',
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $ids = ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => 100, 'description' => 'Submission IDs.'];
        return [
            new ToolDefinition(
                'list_dois',
                'List DOIs',
                'DOIs of the articles of the journal with their deposit state (unregistered, submitted, registered, error, stale), the registration agency configured and the DOI prefix. Filter by state or submission.',
                'dois',
                ['properties' => [
                    'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(self::STATUSES)]],
                    'submissionIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'published' => ['type' => 'boolean', 'description' => 'Only published articles. Default true.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ]],
                ToolRegistry::MANAGERS,
                self::listDois(...),
            ),
            new ToolDefinition(
                'assign_dois',
                'Assign DOIs',
                'Create the DOIs of submissions (article, and galleys when enabled) with the journal\'s DOI prefix and suffix pattern.',
                'dois',
                ['properties' => ['submissionIds' => $ids], 'required' => ['submissionIds']],
                ToolRegistry::MANAGERS,
                self::assign(...),
                write: true,
            ),
            new ToolDefinition(
                'deposit_dois',
                'Deposit DOIs',
                'Deposit the DOIs of published submissions with the registration agency configured for the journal. The deposit runs as a queued job; list_dois shows the state (submitted, then registered or error).',
                'dois',
                ['properties' => ['submissionIds' => $ids], 'required' => ['submissionIds']],
                ToolRegistry::MANAGERS,
                self::deposit(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'mark_dois',
                'Mark DOI state',
                'Mark the DOIs of published submissions as registered (deposited outside OJS), unregistered, or stale (metadata changed, needs a new deposit).',
                'dois',
                ['properties' => ['submissionIds' => $ids, 'status' => ['type' => 'string', 'enum' => ['registered', 'unregistered', 'stale']]], 'required' => ['submissionIds', 'status']],
                ToolRegistry::MANAGERS,
                self::mark(...),
                write: true,
            ),
        ];
    }

    protected static function doiSummary(?Doi $doi): ?array
    {
        return $doi ? ['doiId' => $doi->getId(), 'doi' => $doi->getData('doi'), 'status' => self::STATUSES[(int) $doi->getData('status')] ?? (string) $doi->getData('status')] : null;
    }

    public static function listDois(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $collector = Repo::submission()->getCollector()->filterByContextIds([$context->getId()]);
        if ($ctx->boolArg('published', true)) {
            $collector->filterByStatus([Submission::STATUS_PUBLISHED]);
        }
        $statuses = [];
        foreach ((array) $ctx->arg('status', []) as $name) {
            $id = array_search($name, self::STATUSES, true);
            if ($id === false) {
                throw ToolError::invalid('invalid_argument', 'Unknown status ' . mb_substr((string) $name, 0, 20));
            }
            $statuses[] = $id;
        }
        if ($statuses) {
            $collector->filterByDoiStatuses($statuses);
        }
        if ($ids = $ctx->intList('submissionIds')) {
            $collector->filterBySubmissionIds($ids);
        }
        $total = $collector->getCount();
        $count = min(100, max(1, $ctx->intArg('count', 30)));
        $items = [];
        foreach ($collector->limit($count)->offset(max(0, $ctx->intArg('offset', 0)))->getMany() as $submission) {
            $publication = $submission->getCurrentPublication();
            $galleys = [];
            foreach ($publication->getData('galleys') ?? [] as $galley) {
                if ($galley->getData('doiObject')) {
                    $galleys[] = ['galleyId' => $galley->getId(), 'label' => $galley->getLabel()] + self::doiSummary($galley->getData('doiObject'));
                }
            }
            $items[] = array_filter([
                'submissionId' => $submission->getId(),
                'title' => Formatter::localized($publication->getData('title'), $submission->getData('locale')),
                'status' => Formatter::statusName((int) $submission->getData('status')),
                'publication' => self::doiSummary($publication->getData('doiObject')),
                'galleys' => $galleys,
            ], fn ($v) => $v !== null && $v !== []);
        }
        $agency = $context->getConfiguredDoiAgency();
        return [
            'doiPrefix' => $context->getData(Context::SETTING_DOI_PREFIX),
            'doisEnabled' => (bool) $context->getData(Context::SETTING_ENABLE_DOIS),
            'enabledTypes' => $context->getEnabledDoiTypes(),
            'registrationAgency' => $agency?->getDisplayName(),
            'itemsMax' => $total,
            'items' => $items,
        ];
    }

    /** @return Submission[] submissions of the journal, published when asked */
    protected static function submissions(ToolContext $ctx, bool $published): array
    {
        $ids = $ctx->intList('submissionIds');
        if (!$ids || count($ids) > 100) {
            throw ToolError::invalid('invalid_argument', '"submissionIds" must list 1 to 100 submissions.');
        }
        $submissions = [];
        foreach ($ids as $id) {
            $submission = Repo::submission()->get($id);
            if (!$submission || (int) $submission->getData('contextId') !== $ctx->context()->getId()) {
                throw ToolError::notFound("Submission {$id}");
            }
            if ($published && (int) $submission->getData('status') !== Submission::STATUS_PUBLISHED) {
                throw ToolError::invalid('not_published', "Submission {$id} is not published: only published DOIs can be deposited or marked.");
            }
            $submissions[$id] = $submission;
        }
        return $submissions;
    }

    public static function assign(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        if (empty($context->getData(Context::SETTING_DOI_PREFIX)) || !$context->getData(Context::SETTING_ENABLE_DOIS)) {
            throw ToolError::invalid('dois_not_configured', 'DOIs are not enabled or the journal has no DOI prefix (Distribution › DOIs).');
        }
        $submissions = self::submissions($ctx, false);
        if (!$ctx->confirmed()) {
            return $ctx->preview('Assign DOIs to ' . count($submissions) . ' submission(s) with prefix ' . $context->getData(Context::SETTING_DOI_PREFIX) . '.', ['submissionIds' => array_keys($submissions)]);
        }
        $failures = [];
        $done = 0;
        foreach ($submissions as $submission) {
            $failures = array_merge($failures, Repo::submission()->createDois($submission));
            $ctx->progress(++$done, count($submissions), "DOIs of submission {$submission->getId()}");
        }
        return ['applied' => true, 'submissionIds' => array_keys($submissions), 'failures' => array_map(fn (DoiException $e) => $e->getMessage(), $failures)];
    }

    public static function deposit(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $agency = $context->getConfiguredDoiAgency();
        if (!$agency) {
            throw ToolError::invalid('no_registration_agency', 'No DOI registration agency is configured for the journal (Distribution › DOIs › Registration).');
        }
        $submissions = self::submissions($ctx, true);
        if (!$ctx->confirmed()) {
            return $ctx->preview('Deposit the DOIs of ' . count($submissions) . " submission(s) with {$agency->getDisplayName()}.", ['agency' => $agency->getDisplayName(), 'submissionIds' => array_keys($submissions)]);
        }
        $doiIds = [];
        $done = 0;
        foreach ($submissions as $id => $submission) {
            dispatch(new DepositSubmission($id, $context, $agency));
            $doiIds = array_merge($doiIds, Repo::doi()->getDoisForSubmission($id));
            $ctx->progress(++$done, count($submissions), "Deposit of submission {$id} queued");
        }
        Repo::doi()->markSubmitted($doiIds);
        return ['applied' => true, 'queued' => array_keys($submissions), 'agency' => $agency->getDisplayName(), 'doiCount' => count($doiIds)];
    }

    public static function mark(ToolContext $ctx, array $args): array
    {
        $status = (string) $ctx->arg('status');
        if (!in_array($status, ['registered', 'unregistered', 'stale'], true)) {
            throw ToolError::invalid('invalid_argument', '"status" must be registered, unregistered or stale.');
        }
        $submissions = self::submissions($ctx, true);
        if ($status === 'stale') {
            foreach ($submissions as $id => $submission) {
                $states = array_map(fn ($doiId) => (int) Repo::doi()->get($doiId)?->getData('status'), Repo::doi()->getDoisForSubmission($id));
                if (!array_intersect($states, [Doi::STATUS_SUBMITTED, Doi::STATUS_REGISTERED])) {
                    throw ToolError::invalid('not_deposited', "Submission {$id} was never deposited: it cannot be stale.");
                }
            }
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Mark the DOIs of ' . count($submissions) . " submission(s) as {$status}.", ['submissionIds' => array_keys($submissions), 'status' => $status]);
        }
        foreach (array_keys($submissions) as $id) {
            $doiIds = Repo::doi()->getDoisForSubmission($id);
            match ($status) {
                'registered' => array_map(fn ($doiId) => Repo::doi()->markRegistered($doiId), $doiIds),
                'unregistered' => array_map(fn ($doiId) => Repo::doi()->markUnregistered($doiId), $doiIds),
                'stale' => Repo::doi()->markStale($doiIds),
            };
        }
        return ['applied' => true, 'submissionIds' => array_keys($submissions), 'status' => $status];
    }
}
