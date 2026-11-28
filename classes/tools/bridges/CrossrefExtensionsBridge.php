<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/CrossrefExtensionsBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CrossrefExtensionsBridge
 *
 * @brief crossrefConference: the event data of an issue deposited as conference proceedings
 *  (acronym, edition, theme, dates, place). Deposits themselves go through deposit_dois with the
 *  agency the journal chose.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class CrossrefExtensionsBridge extends Bridge
{
    public function folder(): string
    {
        return 'crossrefConference';
    }

    public function settings(): array
    {
        return [
            'depositorName' => ['type' => 'string', 'description' => 'Depositor name.'],
            'depositorEmail' => ['type' => 'string', 'description' => 'Depositor email.'],
            'conferenceSponsor' => ['type' => 'string', 'description' => 'Sponsor of the conference.'],
            'testMode' => ['type' => 'bool', 'description' => 'Deposit to the Crossref test server.'],
        ];
    }

    public function tools(): array
    {
        return [new ToolDefinition('conference_issue_event', 'Conference data of an issue',
            'crossrefConference: read or set the event data of an issue deposited as proceedings (conferenceAcronym, conferenceNumber, conferenceTheme, and when the TIB conference plugin is off: conferenceDateBegin, conferenceDateEnd, conferencePlaceStreet, conferencePlaceCity, conferencePlaceCountry, conferenceOnline).',
            'ojsbr', ['properties' => ['issueId' => ['type' => 'integer'], 'values' => ['type' => 'object', 'description' => 'Fields to set; omit to read.']], 'required' => ['issueId']],
            ToolRegistry::MANAGERS, fn (ToolContext $ctx, array $a) => $this->event($ctx), write: true)];
    }

    public function event(ToolContext $ctx): array
    {
        $issue = Repo::issue()->get($ctx->requireInt('issueId'), $ctx->context()->getId());
        if (!$issue) {
            throw ToolError::notFound('Issue');
        }
        $fields = $this->plugin()->getIssueEventMetadata()->ownedFields($ctx->context()->getId());
        $current = [];
        foreach ($fields as $field) {
            $current[$field] = $issue->getData($field);
        }
        $values = $ctx->arg('values');
        if (!is_array($values) || !$values) {
            return ['issueId' => $issue->getId(), 'fields' => $current];
        }
        if ($unknown = array_diff(array_keys($values), $fields)) {
            throw ToolError::invalid('unknown_field', 'Not event fields of this journal: ' . implode(', ', $unknown) . '.');
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the conference data of issue ' . $issue->getIssueIdentification() . '.', ['before' => array_intersect_key($current, $values), 'after' => $values]);
        }
        Repo::issue()->edit($issue, $values);
        return ['applied' => true, 'issueId' => $issue->getId(), 'changed' => array_keys($values)];
    }
}
