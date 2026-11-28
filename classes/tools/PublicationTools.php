<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/PublicationTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicationTools
 *
 * @brief The publication tab of the workflow: metadata, contributors, issue and scheduling,
 *  publishing, unpublishing and new versions. Each tool repeats the checks of the core's REST
 *  endpoint (PKPSubmissionController) and calls the same repository methods.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\Mail;
use PKP\db\DAORegistry;
use PKP\mail\mailables\PublicationVersionNotify;
use PKP\notification\Notification;
use PKP\notification\NotificationSubscriptionSettingsDAO;
use PKP\observers\events\MetadataChanged;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;

class PublicationTools
{
    /** Multilingual text fields an editor may change: locale => text. */
    public const TEXT_FIELDS = ['title', 'subtitle', 'prefix', 'abstract', 'coverage', 'type', 'source', 'rights', 'dataAvailability', 'copyrightHolder'];

    /** Controlled vocabularies: locale => [terms]. */
    public const VOCAB_FIELDS = ['keywords', 'subjects', 'disciplines', 'languages', 'supportingAgencies'];

    /** Other fields. */
    public const SCALAR_FIELDS = ['sectionId' => 'integer', 'pages' => 'string', 'urlPath' => 'string', 'licenseUrl' => 'string', 'copyrightYear' => 'integer', 'citationsRaw' => 'string', 'issueId' => 'integer', 'datePublished' => 'string'];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        $publicationId = ['type' => 'integer', 'description' => 'Version; default the current one.'];
        $multilingual = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => text (HTML where OJS allows it), e.g. {"pt_BR": "...", "en": "..."}.'];
        $vocab = ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']], 'description' => 'locale => list of terms; replaces the list of that locale.'];
        $fields = [];
        foreach (self::TEXT_FIELDS as $field) {
            $fields[$field] = $multilingual;
        }
        foreach (self::VOCAB_FIELDS as $field) {
            $fields[$field] = $vocab;
        }
        foreach (self::SCALAR_FIELDS as $field => $type) {
            $fields[$field] = ['type' => $type];
        }
        $fields['issueId']['description'] = 'Assign to an issue without publishing (use publish_publication to schedule or publish).';
        $fields['datePublished']['description'] = 'YYYY-MM-DD.';

        return [
            new ToolDefinition(
                'update_publication_metadata',
                'Edit metadata',
                'Change the metadata of an unpublished version (title, abstract, keywords, section, pages, license, references...). A published version cannot be changed: create a new version first.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId] + $fields, 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::updateMetadata(...),
                write: true,
            ),
            new ToolDefinition(
                'update_contributor',
                'Edit contributor',
                'Change a contributor (author) of an unpublished version: names, email, country, URL, biography, competing interests, listing in browse.',
                'publication',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'publicationId' => $publicationId,
                    'contributorId' => ['type' => 'integer'],
                    'givenName' => $multilingual,
                    'familyName' => $multilingual,
                    'preferredPublicName' => $multilingual,
                    'biography' => $multilingual,
                    'competingInterests' => $multilingual,
                    'email' => ['type' => 'string'],
                    'country' => ['type' => 'string', 'description' => 'ISO 3166-1 alpha-2.'],
                    'url' => ['type' => 'string'],
                    'includeInBrowse' => ['type' => 'boolean'],
                ], 'required' => ['submissionId', 'contributorId']],
                ToolRegistry::EDITORS,
                self::updateContributor(...),
                write: true,
            ),
            new ToolDefinition(
                'publish_publication',
                'Schedule or publish',
                'Publish a version, or schedule it in an unpublished issue. Pass issueId to assign the issue first. OJS checks its publishing requirements (issue, section, required metadata) and reports what is missing.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId, 'issueId' => ['type' => 'integer'], 'datePublished' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default the issue date or today.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::publish(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'unpublish_publication',
                'Unpublish',
                'Take a published or scheduled version off the site (it returns to unpublished).',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::unpublish(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'create_publication_version',
                'New version',
                'Create a new version of a published submission, to correct its metadata or files. The participants are notified.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => ['type' => 'integer', 'description' => 'Version to copy; default the current one.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::createVersion(...),
                write: true,
            ),
        ];
    }

    /** A version of the submission (default current). */
    public static function publication(ToolContext $ctx, Submission $submission): Publication
    {
        $publicationId = $ctx->intArg('publicationId');
        $publication = $publicationId ? Repo::publication()->get($publicationId) : $submission->getCurrentPublication();
        if (!$publication || (int) $publication->getData('submissionId') !== $submission->getId()) {
            throw ToolError::notFound('Publication');
        }
        return $publication;
    }

    /** PublicationWritePolicy: an assignment that may change metadata, or a manager. */
    protected static function requireCanEdit(ToolContext $ctx, Submission $submission): void
    {
        if (!$ctx->session->hasAnyRole($ctx->context()->getId(), [Role::ROLE_ID_SITE_ADMIN])
            && !Repo::submission()->canEditPublication($submission->getId(), $ctx->session->user->getId())) {
            throw ToolError::denied('cannot_edit_publication', 'The account may not edit the publication of this submission (no assignment with permission to change metadata).');
        }
    }

    /** Production stage roles for publishing, as the core endpoint requires. */
    protected static function requireProduction(ToolContext $ctx, Submission $submission): void
    {
        $ctx->session->requireStageRole($ctx->context(), $submission, WORKFLOW_STAGE_ID_PRODUCTION, ToolRegistry::EDITORS, 'Publishing');
    }

    protected static function vocabValue(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => list of terms.");
        }
        $out = [];
        foreach ($value as $locale => $terms) {
            $out[$locale] = array_values(array_map(fn ($t) => ['name' => trim((string) $t)], array_filter((array) $terms, fn ($t) => is_scalar($t) && trim((string) $t) !== '')));
        }
        return $out;
    }

    public static function updateMetadata(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireCanEdit($ctx, $submission);
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::denied('published', 'A published version cannot be changed: create_publication_version first.');
        }

        $params = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => text.");
                }
                $params[$field] = array_map(fn ($v) => $v === null ? null : (string) $v, $args[$field]);
            }
        }
        foreach (self::VOCAB_FIELDS as $field) {
            if (array_key_exists($field, $args)) {
                $params[$field] = self::vocabValue($args[$field], $field);
            }
        }
        foreach (self::SCALAR_FIELDS as $field => $type) {
            if (array_key_exists($field, $args)) {
                $params[$field] = $args[$field] === null || $args[$field] === '' ? null : ($type === 'integer' ? (int) $args[$field] : (string) $args[$field]);
            }
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field to change.');
        }
        if (isset($params['issueId']) && !Repo::issue()->get($params['issueId'], $context->getId())) {
            throw ToolError::notFound('Issue');
        }
        $params['id'] = $publication->getId();
        $params['submissionId'] = $submission->getId();
        $errors = Repo::publication()->validate($publication, $params, $submission, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the change: ' . WorkflowTools::flattenErrors($errors), $errors);
        }

        $changes = [];
        foreach ($params as $field => $value) {
            if (!in_array($field, ['id', 'submissionId'], true)) {
                $changes[$field] = ['before' => $publication->getData($field), 'after' => $value];
            }
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change ' . implode(', ', array_keys($changes)) . " of submission {$submission->getId()} (version {$publication->getData('version')}).", ['publicationId' => $publication->getId(), 'changes' => $changes]);
        }
        Repo::publication()->edit($publication, $params);
        event(new MetadataChanged($submission));
        return ['applied' => true, 'publicationId' => $publication->getId(), 'changed' => array_keys($changes)];
    }

    public static function updateContributor(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireCanEdit($ctx, $submission);
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::denied('published', 'A published version cannot be changed: create_publication_version first.');
        }
        $author = Repo::author()->get($ctx->requireInt('contributorId'), $publication->getId());
        if (!$author) {
            throw ToolError::notFound('Contributor');
        }
        $params = [];
        foreach (['givenName', 'familyName', 'preferredPublicName', 'biography', 'competingInterests'] as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => text.");
                }
                $params[$field] = $args[$field];
            }
        }
        foreach (['email', 'country', 'url'] as $field) {
            if (array_key_exists($field, $args)) {
                $params[$field] = $args[$field] === null ? null : (string) $args[$field];
            }
        }
        if (array_key_exists('includeInBrowse', $args)) {
            $params['includeInBrowse'] = $ctx->boolArg('includeInBrowse');
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field to change.');
        }
        $errors = Repo::author()->validate($author, $params, $submission, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the change: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        foreach ($params as $field => $value) {
            $changes[$field] = ['before' => $author->getData($field), 'after' => $value];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change contributor {$author->getFullName(false)} of submission {$submission->getId()}.", ['changes' => $changes]);
        }
        Repo::author()->edit($author, $params);
        return ['applied' => true, 'contributorId' => $author->getId(), 'changed' => array_keys($changes)];
    }

    public static function publish(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireProduction($ctx, $submission);
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::invalid('already_published', 'This version is already published.');
        }

        $issue = null;
        if ($issueId = $ctx->intArg('issueId')) {
            $issue = Repo::issue()->get($issueId, $context->getId());
            if (!$issue) {
                throw ToolError::notFound('Issue');
            }
        } elseif ($publication->getData('issueId')) {
            $issue = Repo::issue()->get((int) $publication->getData('issueId'), $context->getId());
        }
        $datePublished = $ctx->arg('datePublished');
        if ($datePublished !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $datePublished) || !strtotime((string) $datePublished))) {
            throw ToolError::invalid('invalid_argument', '"datePublished" must be a date YYYY-MM-DD.');
        }

        // Check on a copy with the new issue and date, so the preview reports what is missing.
        $candidate = clone $publication;
        if ($issueId) {
            $candidate->setData('issueId', $issueId);
        }
        if ($datePublished) {
            $candidate->setData('datePublished', $datePublished);
        }
        $errors = Repo::publication()->validatePublish($candidate, $submission, (array) $context->getData('supportedSubmissionLocales'), (string) $submission->getData('locale'));
        if ($errors) {
            throw ToolError::invalid('cannot_publish', 'OJS cannot publish this version yet: ' . WorkflowTools::flattenErrors($errors), $errors);
        }

        $scheduled = $issue && !$issue->getData('published');
        $plan = [
            'publicationId' => $publication->getId(),
            'version' => $publication->getData('version'),
            'issue' => $issue ? ['issueId' => $issue->getId(), 'identification' => $issue->getIssueIdentification(), 'published' => (bool) $issue->getData('published')] : null,
            'result' => $scheduled ? 'scheduled (goes online when the issue is published)' : 'published now',
            'datePublished' => $datePublished,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($scheduled ? 'Schedule' : 'Publish') . " submission {$submission->getId()}" . ($issue ? ' in ' . $issue->getIssueIdentification() : '') . '.', $plan);
        }

        $changes = [];
        if ($issueId) {
            $changes['issueId'] = $issueId;
        }
        if ($datePublished) {
            $changes['datePublished'] = $datePublished;
        }
        if ($changes) {
            Repo::publication()->edit($publication, $changes);
            $publication = Repo::publication()->get($publication->getId());
        }
        Repo::publication()->publish($publication);
        foreach (StageAssignment::withSubmissionIds([$submission->getId()])->get() as $assignment) {
            if ($assignment->userGroup && $assignment->userGroup->roleId === Role::ROLE_ID_AUTHOR) {
                $assignment->canChangeMetadata = 0;
                $assignment->save();
            }
        }
        $publication = Repo::publication()->get($publication->getId());
        return ['applied' => true, 'status' => Formatter::statusName((int) $publication->getData('status')), 'datePublished' => $publication->getData('datePublished')] + $plan;
    }

    public static function unpublish(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireProduction($ctx, $submission);
        if (!in_array((int) $publication->getData('status'), [Submission::STATUS_PUBLISHED, Submission::STATUS_SCHEDULED], true)) {
            throw ToolError::invalid('not_published', 'This version is not published or scheduled.');
        }
        $plan = ['publicationId' => $publication->getId(), 'version' => $publication->getData('version'), 'status' => Formatter::statusName((int) $publication->getData('status'))];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Unpublish version {$publication->getData('version')} of submission {$submission->getId()}: it leaves the site.", $plan);
        }
        Repo::publication()->unpublish($publication);
        return ['applied' => true] + $plan;
    }

    public static function createVersion(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireProduction($ctx, $submission);
        if ((int) $submission->getCurrentPublication()->getData('status') !== Submission::STATUS_PUBLISHED) {
            throw ToolError::invalid('not_published', 'A new version is created from a published submission; this one is not published.');
        }
        $plan = ['copyOf' => ['publicationId' => $publication->getId(), 'version' => $publication->getData('version')]];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Create a new version of submission {$submission->getId()}; its participants are notified.", $plan);
        }
        $newId = Repo::publication()->version($publication);

        // As PKPSubmissionController::versionPublication().
        $notificationManager = new NotificationManager();
        /** @var NotificationSubscriptionSettingsDAO $subscriptions */
        $subscriptions = DAORegistry::getDAO('NotificationSubscriptionSettingsDAO');
        foreach (Repo::user()->getCollector()->filterByContextIds([$context->getId()])->assignedTo($submission->getId())->getMany() as $user) {
            $notification = $notificationManager->createNotification($user->getId(), Notification::NOTIFICATION_TYPE_SUBMISSION_NEW_VERSION, $context->getId(), Application::ASSOC_TYPE_SUBMISSION, $submission->getId(), Notification::NOTIFICATION_LEVEL_TASK);
            if (!$notification || in_array(Notification::NOTIFICATION_TYPE_SUBMISSION_NEW_VERSION, $subscriptions->getNotificationSubscriptionSettings(NotificationSubscriptionSettingsDAO::BLOCKED_EMAIL_NOTIFICATION_KEY, $user->getId(), $context->getId()))) {
                continue;
            }
            $template = Repo::emailTemplate()->getByKey($context->getId(), PublicationVersionNotify::getEmailTemplateKey());
            $mailable = (new PublicationVersionNotify($context, $submission))
                ->from($context->getData('contactEmail'), $context->getData('contactName'))
                ->recipients([$user])
                ->body($template->getLocalizedData('body'))
                ->subject($template->getLocalizedData('subject'))
                ->allowUnsubscribe($notification);
            Mail::send($mailable);
        }
        $new = Repo::publication()->get($newId);
        return ['applied' => true, 'publicationId' => $newId, 'version' => $new?->getData('version')] + $plan;
    }
}
