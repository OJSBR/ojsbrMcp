<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/ReviewerLattesBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewerLattesBridge
 *
 * @brief reviewerLattes: the Lattes CV (CNPq) of reviewers, kept by the plugin in the account's
 *  URL: which reviewers lack one, and setting it (validated and normalised by the plugin).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;
use PKP\security\Role;

class ReviewerLattesBridge extends Bridge
{
    public const CLASS_NAME = 'APP\\plugins\\generic\\reviewerLattes\\ReviewerLattesPlugin';

    public function folder(): string
    {
        return 'reviewerLattes';
    }

    public function settings(): array
    {
        return [
            'requiredScope' => ['type' => 'string', 'description' => 'Who must give a Lattes link: none, brazil (reviewers in Brazil) or all.'],
            'studentEmailPatterns' => ['type' => 'string', 'description' => 'One pattern per line: emails of students, kept from reviewing.'],
        ];
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'reviewers_lattes',
                'Reviewers and Lattes',
                'reviewerLattes: reviewers of the journal with their Lattes CV link, or only those without one (missingOnly).',
                'ojsbr',
                ['properties' => ['missingOnly' => ['type' => 'boolean'], 'country' => ['type' => 'string', 'description' => 'ISO country, e.g. BR.'], 'count' => ['type' => 'integer', 'maximum' => 200]]],
                ToolRegistry::DECIDERS,
                fn (ToolContext $ctx, array $args) => $this->list($ctx),
            ),
            new ToolDefinition(
                'set_reviewer_lattes',
                'Set Lattes link',
                'reviewerLattes: save the Lattes CV of a user (16-digit Lattes ID, K-ID or URL), validated and normalised as the plugin does.',
                'ojsbr',
                ['properties' => ['userId' => ['type' => 'integer'], 'lattes' => ['type' => 'string']], 'required' => ['userId', 'lattes']],
                ToolRegistry::MANAGERS,
                fn (ToolContext $ctx, array $args) => $this->set($ctx),
                write: true,
            ),
        ];
    }

    public function list(ToolContext $ctx): array
    {
        $class = $this->requireClass(self::CLASS_NAME);
        $collector = Repo::user()->getCollector()->filterByContextIds([$ctx->context()->getId()])->filterByRoleIds([Role::ROLE_ID_REVIEWER]);
        $items = [];
        foreach ($collector->getMany() as $user) {
            if ($ctx->arg('country') && strtoupper((string) $user->getCountry()) !== strtoupper((string) $ctx->arg('country'))) {
                continue;
            }
            $lattes = $class::normalizeLattesUrl((string) $user->getUrl());
            if ($ctx->boolArg('missingOnly') && $lattes) {
                continue;
            }
            $items[] = Formatter::user($user) + ['country' => $user->getCountry(), 'lattes' => $lattes];
            if (count($items) >= min(200, $ctx->intArg('count', 100))) {
                break;
            }
        }
        return ['scope' => $this->plugin()->requiredScope($ctx->context()->getId()), 'items' => $items];
    }

    public function set(ToolContext $ctx): array
    {
        $class = $this->requireClass(self::CLASS_NAME);
        $user = Repo::user()->get($ctx->requireInt('userId'), true);
        if (!$user || !Repo::user()->getCollector()->filterByUserIds([$user->getId()])->filterByContextIds([$ctx->context()->getId()])->getCount()) {
            throw ToolError::notFound('User');
        }
        $url = $class::normalizeLattesUrl($ctx->requireString('lattes'));
        if (!$url) {
            throw ToolError::invalid('invalid_lattes', 'Not a Lattes CV: give the 16-digit Lattes ID, the K-ID or the lattes.cnpq.br address.');
        }
        $plan = ['user' => Formatter::user($user), 'before' => $user->getUrl(), 'after' => $url];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Save the Lattes CV of {$user->getFullName()}.", $plan);
        }
        Repo::user()->edit($user, ['url' => $url]);
        return ['applied' => true] + $plan;
    }
}
