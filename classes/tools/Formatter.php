<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/Formatter.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Formatter
 *
 * @brief The shapes the tools return: only the fields an editor's task needs, with stable names
 *  in English (stage and status names as words, not only numbers), multilingual fields as
 *  locale => value maps without empty locales.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\core\PKPApplication;
use PKP\user\User;

class Formatter
{
    public const STAGES = [
        WORKFLOW_STAGE_ID_SUBMISSION => 'submission',
        WORKFLOW_STAGE_ID_INTERNAL_REVIEW => 'internal_review',
        WORKFLOW_STAGE_ID_EXTERNAL_REVIEW => 'review',
        WORKFLOW_STAGE_ID_EDITING => 'copyediting',
        WORKFLOW_STAGE_ID_PRODUCTION => 'production',
    ];

    public const STATUSES = [
        Submission::STATUS_QUEUED => 'queued',
        Submission::STATUS_PUBLISHED => 'published',
        Submission::STATUS_DECLINED => 'declined',
        Submission::STATUS_SCHEDULED => 'scheduled',
    ];

    public static function stageName(?int $stageId): ?string
    {
        return $stageId === null ? null : (self::STAGES[$stageId] ?? (string) $stageId);
    }

    /** A stage given as a name or a number. */
    public static function stageId(mixed $stage): ?int
    {
        if ($stage === null || $stage === '') {
            return null;
        }
        if (is_numeric($stage)) {
            return isset(self::STAGES[(int) $stage]) ? (int) $stage : null;
        }
        $id = array_search((string) $stage, self::STAGES, true);
        return $id === false ? null : (int) $id;
    }

    public static function statusName(?int $status): ?string
    {
        return $status === null ? null : (self::STATUSES[$status] ?? (string) $status);
    }

    /** locale => value, without empty values. */
    public static function multilingual(mixed $value): ?array
    {
        if (!is_array($value)) {
            return $value === null || $value === '' ? null : ['und' => $value];
        }
        $value = array_filter($value, fn ($v) => $v !== null && $v !== '' && $v !== []);
        return $value ?: null;
    }

    /** One value of a multilingual field: the preferred locale, else the first one present. */
    public static function localized(mixed $value, ?string $locale = null): ?string
    {
        if (!is_array($value)) {
            return $value === null ? null : (string) $value;
        }
        $locale ??= \PKP\facades\Locale::getLocale();
        if (!empty($value[$locale])) {
            return is_string($value[$locale]) ? $value[$locale] : null;
        }
        foreach ($value as $v) {
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        return null;
    }

    /** Controlled vocabulary (keywords, subjects...): locale => [terms]. */
    public static function vocab(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $locale => $terms) {
            $names = [];
            foreach ((array) $terms as $term) {
                $names[] = is_array($term) ? (string) ($term['name'] ?? '') : (string) $term;
            }
            $names = array_values(array_filter($names, fn ($n) => $n !== ''));
            if ($names) {
                $out[$locale] = $names;
            }
        }
        return $out ?: null;
    }

    public static function user(?User $user, bool $withEmail = true): ?array
    {
        if (!$user) {
            return null;
        }
        $data = [
            'userId' => $user->getId(),
            'fullName' => $user->getFullName(),
            'username' => $user->getUsername(),
        ];
        if ($withEmail) {
            $data['email'] = $user->getEmail();
        }
        $affiliation = $user->getLocalizedData('affiliation');
        if ($affiliation) {
            $data['affiliation'] = $affiliation;
        }
        if ($user->getData('orcid')) {
            $data['orcid'] = $user->getData('orcid');
        }
        return $data;
    }

    public static function date(?string $date): ?string
    {
        return $date ?: null;
    }

    /** Workflow page of a submission, to hand over to the person. */
    public static function workflowUrl(Context $context, Submission $submission): string
    {
        $request = Application::get()->getRequest();
        return $request->getDispatcher()->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'dashboard', 'editorial', null, ['workflowSubmissionId' => $submission->getId()]);
    }

    public static function authors(Publication $publication, bool $withEmail = true): array
    {
        $authors = [];
        foreach ($publication->getData('authors') ?? [] as $author) {
            $item = [
                'contributorId' => $author->getId(),
                'fullName' => $author->getFullName(false),
                'givenName' => self::multilingual($author->getData('givenName')),
                'familyName' => self::multilingual($author->getData('familyName')),
                'affiliation' => $author->getLocalizedAffiliationNamesAsString() ?: null,
                'country' => $author->getData('country') ?: null,
                'orcid' => $author->getData('orcid') ?: null,
                'role' => $author->getLocalizedUserGroupName(),
                'primaryContact' => (int) $publication->getData('primaryContactId') === (int) $author->getId(),
                'includeInBrowse' => (bool) $author->getIncludeInBrowse(),
                'sequence' => (int) $author->getSequence(),
            ];
            if ($withEmail) {
                $item['email'] = $author->getData('email');
            }
            $authors[] = array_filter($item, fn ($v) => $v !== null);
        }
        return $authors;
    }

    /** A line of a list of submissions. */
    public static function submissionSummary(Submission $submission, Context $context, array $sectionTitles): array
    {
        $publication = $submission->getCurrentPublication();
        $authors = $publication ? array_map(fn ($a) => $a->getFullName(false), iterator_to_array($publication->getData('authors') ?? [])) : [];
        $sectionId = $publication?->getData('sectionId');
        return [
            'submissionId' => $submission->getId(),
            'title' => $publication ? self::localized($publication->getData('title'), $submission->getData('locale')) : null,
            'authors' => implode('; ', $authors),
            'sectionId' => $sectionId,
            'section' => $sectionTitles[$sectionId] ?? null,
            'stageId' => (int) $submission->getData('stageId'),
            'stage' => self::stageName((int) $submission->getData('stageId')),
            'status' => self::statusName((int) $submission->getData('status')),
            'submissionProgress' => $submission->getData('submissionProgress') ?: null,
            'locale' => $submission->getData('locale'),
            'dateSubmitted' => self::date($submission->getData('dateSubmitted')),
            'dateLastActivity' => self::date($submission->getData('dateLastActivity')),
            'issueId' => $publication?->getData('issueId'),
        ];
    }

    /** Section titles of a journal, by id. */
    public static function sectionTitles(Context $context): array
    {
        $titles = [];
        foreach (Repo::section()->getCollector()->filterByContextIds([$context->getId()])->getMany() as $section) {
            $titles[$section->getId()] = $section->getLocalizedTitle();
        }
        return $titles;
    }

    /** The editorial metadata of a version of a submission. */
    public static function publication(Publication $publication, array $sectionTitles, bool $withEmails = true): array
    {
        $data = [
            'publicationId' => $publication->getId(),
            'version' => $publication->getData('version'),
            'status' => self::statusName((int) $publication->getData('status')),
            'locale' => $publication->getData('locale'),
            'title' => self::multilingual($publication->getData('title')),
            'subtitle' => self::multilingual($publication->getData('subtitle')),
            'prefix' => self::multilingual($publication->getData('prefix')),
            'abstract' => self::multilingual($publication->getData('abstract')),
            'keywords' => self::vocab($publication->getData('keywords')),
            'subjects' => self::vocab($publication->getData('subjects')),
            'disciplines' => self::vocab($publication->getData('disciplines')),
            'languages' => self::vocab($publication->getData('languages')),
            'supportingAgencies' => self::vocab($publication->getData('supportingAgencies')),
            'coverage' => self::multilingual($publication->getData('coverage')),
            'type' => self::multilingual($publication->getData('type')),
            'source' => self::multilingual($publication->getData('source')),
            'rights' => self::multilingual($publication->getData('rights')),
            'dataAvailability' => self::multilingual($publication->getData('dataAvailability')),
            'sectionId' => $publication->getData('sectionId'),
            'section' => $sectionTitles[$publication->getData('sectionId')] ?? null,
            'issueId' => $publication->getData('issueId'),
            'pages' => $publication->getData('pages'),
            'datePublished' => self::date($publication->getData('datePublished')),
            'urlPath' => $publication->getData('urlPath'),
            'licenseUrl' => $publication->getData('licenseUrl'),
            'copyrightHolder' => self::multilingual($publication->getData('copyrightHolder')),
            'copyrightYear' => $publication->getData('copyrightYear'),
            'doi' => $publication->getDoi(),
            'authors' => self::authors($publication, $withEmails),
            'galleys' => [],
        ];
        $citations = $publication->getData('citationsRaw');
        if ($citations) {
            $data['citationsRaw'] = $citations;
        }
        foreach ($publication->getData('galleys') ?? [] as $galley) {
            $data['galleys'][] = array_filter([
                'galleyId' => $galley->getId(),
                'label' => $galley->getLabel(),
                'locale' => $galley->getLocale(),
                'fileId' => $galley->getData('submissionFileId'),
                'remoteUrl' => $galley->getData('urlRemote') ?: null,
            ], fn ($v) => $v !== null);
        }
        return array_filter($data, fn ($v) => $v !== null && $v !== []);
    }
}
