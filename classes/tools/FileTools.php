<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/FileTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class FileTools
 *
 * @brief Files of a submission: listing, reading (the file itself, or its text through the
 *  core's search parsers), uploading to a file stage, and galleys. Which file stages the account
 *  may read or change follows Repo::submissionFile()->getAssignedFileStages(), as the core's
 *  files endpoint does.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\submission\Submission;
use PKP\db\DAORegistry;
use PKP\file\FileManager;
use PKP\search\SearchFileParser;
use PKP\security\authorization\SubmissionFileAccessPolicy;
use PKP\security\Role;
use PKP\submissionFile\SubmissionFile;
use ReflectionClass;

class FileTools
{
    /** File stages an agent may upload to. */
    public const UPLOAD_STAGES = ['submission', 'review_file', 'review_revision', 'internal_review_file', 'internal_review_revision', 'final', 'copyedit', 'production_ready', 'proof', 'attachment'];

    /** @return array<int, string> */
    public static function fileStages(): array
    {
        static $stages = null;
        if ($stages === null) {
            $stages = [];
            foreach ((new ReflectionClass(SubmissionFile::class))->getConstants() as $name => $value) {
                if (str_starts_with($name, 'SUBMISSION_FILE_') && is_int($value)) {
                    $stages[$value] = strtolower(substr($name, strlen('SUBMISSION_FILE_')));
                }
            }
        }
        return $stages;
    }

    public static function fileStageName(int $fileStage): string
    {
        return self::fileStages()[$fileStage] ?? (string) $fileStage;
    }

    public static function fileStageId(string $name): ?int
    {
        $id = array_search($name, self::fileStages(), true);
        return $id === false ? null : (int) $id;
    }

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        return [
            new ToolDefinition(
                'list_submission_files',
                'List files',
                'Files of a submission the account may read, by file stage (submission, review_file, review_revision, final, copyedit, production_ready, proof...), with name, type, size, genre and uploader.',
                'files',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'fileStages' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'reviewRoundId' => ['type' => 'integer'],
                ], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::listFiles(...),
            ),
            new ToolDefinition(
                'get_submission_file',
                'Read file',
                'Contents of a submission file: "text" extracts the text (PDF, Word, HTML, XML, plain text) with the parsers OJS uses for search; "file" returns the file itself (base64) up to the size limit.',
                'files',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'fileId' => ['type' => 'integer'],
                    'format' => ['type' => 'string', 'enum' => ['text', 'file'], 'description' => 'Default text.'],
                ], 'required' => ['submissionId', 'fileId']],
                ToolRegistry::EDITORS,
                self::getFile(...),
            ),
            new ToolDefinition(
                'upload_submission_file',
                'Upload file',
                'Upload a file to a file stage of a submission (e.g. a copyedited version, a production-ready file, a file for review). Content in base64.',
                'files',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'fileStage' => ['type' => 'string', 'enum' => self::UPLOAD_STAGES],
                    'fileName' => ['type' => 'string', 'description' => 'Name with extension, e.g. article-copyedited.docx'],
                    'contentBase64' => ['type' => 'string'],
                    'genreId' => ['type' => 'integer', 'description' => 'File type (get_journal genres).'],
                    'reviewRoundId' => ['type' => 'integer', 'description' => 'For review file stages; default the current round.'],
                ], 'required' => ['submissionId', 'fileStage', 'fileName', 'contentBase64']],
                ToolRegistry::EDITORS,
                self::uploadFile(...),
                write: true,
            ),
            new ToolDefinition(
                'create_galley',
                'Create galley',
                'Add a galley (PDF, HTML, XML...) to a version in production, with an uploaded file (base64) or a remote URL.',
                'files',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'publicationId' => ['type' => 'integer', 'description' => 'Default the current version.'],
                    'label' => ['type' => 'string', 'description' => 'e.g. PDF, HTML.'],
                    'locale' => ['type' => 'string'],
                    'fileName' => ['type' => 'string'],
                    'contentBase64' => ['type' => 'string'],
                    'genreId' => ['type' => 'integer', 'description' => 'Default the article text genre.'],
                    'urlRemote' => ['type' => 'string', 'description' => 'Instead of a file.'],
                ], 'required' => ['submissionId', 'label']],
                ToolRegistry::EDITORS,
                self::createGalley(...),
                write: true,
            ),
        ];
    }

    public static function fileSummary(SubmissionFile $file): array
    {
        $info = app()->get('file')->get((int) $file->getData('fileId'));
        return array_filter([
            'fileId' => $file->getId(),
            'name' => $file->getLocalizedData('name'),
            'fileStage' => self::fileStageName((int) $file->getData('fileStage')),
            'genreId' => $file->getData('genreId'),
            'mimetype' => $info?->mimetype,
            'size' => $info && app()->get('file')->fs->fileExists($info->path) ? app()->get('file')->fs->fileSize($info->path) : null,
            'reviewRoundId' => (int) $file->getData('assocType') === Application::ASSOC_TYPE_REVIEW_ROUND ? (int) $file->getData('assocId') : null,
            'uploaderUserId' => $file->getData('uploaderUserId'),
            'createdAt' => $file->getData('createdAt'),
            'updatedAt' => $file->getData('updatedAt'),
        ], fn ($v) => $v !== null);
    }

    /** File stages the account may read or change in this submission. */
    protected static function allowedStages(ToolContext $ctx, Submission $submission, int $mode): array
    {
        $stages = $ctx->session->accessibleStages($ctx->context(), $submission);
        return Repo::submissionFile()->getAssignedFileStages($stages, $mode);
    }

    public static function listFiles(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $allowed = self::allowedStages($ctx, $submission, SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_READ);
        $requested = [];
        foreach ((array) $ctx->arg('fileStages', []) as $name) {
            $id = self::fileStageId((string) $name);
            if ($id === null || !in_array($id, $allowed, true)) {
                throw ToolError::denied('file_stage_not_allowed', 'File stage not available to the account: ' . mb_substr((string) $name, 0, 32));
            }
            $requested[] = $id;
        }
        $collector = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByFileStages($requested ?: $allowed);
        if ($roundId = $ctx->intArg('reviewRoundId')) {
            $collector->filterByReviewRoundIds([$roundId]);
        }
        $files = array_values(array_map(self::fileSummary(...), $collector->getMany()->all()));
        return ['submissionId' => $submission->getId(), 'files' => $files];
    }

    public static function getFile(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $file = Repo::submissionFile()->get($ctx->requireInt('fileId'));
        if (!$file || (int) $file->getData('submissionId') !== $submission->getId()) {
            throw ToolError::notFound('File');
        }
        self::requireReadable($ctx, $submission, $file);
        $info = app()->get('file')->get((int) $file->getData('fileId'));
        if (!$info || !app()->get('file')->fs->fileExists($info->path)) {
            throw new ToolError('file_missing', 'The file is missing from the files directory.');
        }
        $summary = self::fileSummary($file);
        $format = (string) $ctx->arg('format', 'text');

        if ($format === 'file') {
            $limit = $ctx->plugin->getMaxFileBytes();
            if (($summary['size'] ?? 0) > $limit) {
                throw ToolError::invalid('file_too_large', 'The file is larger than the limit of ' . round($limit / 1048576, 1) . ' MB set for the plugin; ask for format=text.');
            }
            $content = app()->get('file')->fs->read($info->path);
            return $summary + ['format' => 'file', '_mcpContent' => [[
                'type' => 'resource',
                'resource' => [
                    'uri' => 'ojs://' . $ctx->context()->getPath() . '/submissions/' . $submission->getId() . '/files/' . $file->getId(),
                    'mimeType' => $info->mimetype ?: 'application/octet-stream',
                    'blob' => base64_encode($content),
                ],
            ]]];
        }

        $ctx->progress(0, null, 'Extracting text');
        $parser = SearchFileParser::fromFile($file);
        $text = '';
        if ($parser && $parser->open()) {
            while (($chunk = $parser->read()) !== false && strlen($text) < 2_000_000) {
                $text .= $chunk . ' ';
            }
            $parser->close();
        }
        $text = trim(preg_replace('/[ \t]+/', ' ', (string) $text));
        if ($text === '') {
            throw ToolError::invalid('no_text', 'No text could be extracted from this file type on this server; ask for format=file.');
        }
        return $summary + ['format' => 'text', 'truncated' => strlen($text) >= 2_000_000, 'text' => mb_substr($text, 0, 1_000_000)];
    }

    /**
     * The account may read this file: a file stage its assignments give access to (as the core's
     * files endpoint); a review attachment only with an editorial role on that review stage; a
     * discussion file only if the account may see the discussion.
     */
    protected static function requireReadable(ToolContext $ctx, Submission $submission, SubmissionFile $file): void
    {
        $stage = (int) $file->getData('fileStage');
        if (in_array($stage, self::allowedStages($ctx, $submission, SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_READ), true)) {
            return;
        }
        if ($stage === SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT && (int) $file->getData('assocType') === Application::ASSOC_TYPE_REVIEW_ASSIGNMENT) {
            $assignment = Repo::reviewAssignment()->get((int) $file->getData('assocId'));
            $stages = $ctx->session->accessibleStages($ctx->context(), $submission);
            if ($assignment && (int) $assignment->getSubmissionId() === $submission->getId()
                && array_intersect($stages[(int) $assignment->getStageId()] ?? [], ToolRegistry::EDITORS)) {
                return;
            }
        }
        if (in_array($stage, [SubmissionFile::SUBMISSION_FILE_QUERY, SubmissionFile::SUBMISSION_FILE_NOTE], true) && (int) $file->getData('assocType') === Application::ASSOC_TYPE_NOTE) {
            $note = \PKP\note\Note::find((int) $file->getData('assocId'));
            $query = $note && (int) $note->assocType === Application::ASSOC_TYPE_QUERY ? \PKP\query\Query::find((int) $note->assocId) : null;
            if ($query && DiscussionTools::canSee($ctx, $submission, $query)) {
                return;
            }
        }
        throw ToolError::notFound('File');
    }

    /** Decode the base64 of an upload, within the size limit, into a temporary file. */
    protected static function temporaryFile(ToolContext $ctx, string $base64): string
    {
        $content = base64_decode(preg_replace('/^data:[^,]*,/', '', $base64), true);
        if ($content === false || $content === '') {
            throw ToolError::invalid('invalid_content', '"contentBase64" is not valid base64.');
        }
        if (strlen($content) > $ctx->plugin->getMaxFileBytes()) {
            throw ToolError::invalid('file_too_large', 'The file is larger than the limit set for the plugin.');
        }
        $path = tempnam(sys_get_temp_dir(), 'ojsbrmcp');
        file_put_contents($path, $content);
        return $path;
    }

    protected static function safeFileName(string $name): string
    {
        $name = trim(preg_replace('/[\\\\\/\x00-\x1f]+/', '_', $name));
        if ($name === '' || !preg_match('/\.[A-Za-z0-9]{1,10}$/', $name)) {
            throw ToolError::invalid('invalid_file_name', '"fileName" must have an extension, e.g. article.pdf');
        }
        return mb_substr($name, 0, 200);
    }

    /** Store a file and create its submission file. */
    protected static function store(ToolContext $ctx, Submission $submission, string $base64, string $fileName, array $params): int
    {
        $context = $ctx->context();
        $tmp = self::temporaryFile($ctx, $base64);
        $extension = (new FileManager())->parseFileExtension($fileName);
        try {
            $fileId = app()->get('file')->add($tmp, Repo::submissionFile()->getSubmissionDir($context->getId(), $submission->getId()) . '/' . uniqid() . '.' . $extension);
        } finally {
            @unlink($tmp);
        }
        $params += [
            'fileId' => $fileId,
            'submissionId' => $submission->getId(),
            'uploaderUserId' => $ctx->session->user->getId(),
            'name' => [$submission->getData('locale') => $fileName],
        ];
        $errors = Repo::submissionFile()->validate(null, $params, $context->getSupportedSubmissionMetadataLocales(), $submission->getData('locale'));
        if ($errors) {
            app()->get('file')->delete($fileId);
            throw ToolError::invalid('validation_failed', 'OJS refused the file: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        return Repo::submissionFile()->add(Repo::submissionFile()->newDataObject($params));
    }

    protected static function genreId(ToolContext $ctx, ?int $default = null): ?int
    {
        $genreId = $ctx->intArg('genreId', $default);
        if ($genreId === null) {
            return null;
        }
        $genre = DAORegistry::getDAO('GenreDAO')->getById($genreId, $ctx->context()->getId());
        if (!$genre) {
            throw ToolError::invalid('invalid_genre', 'File type (genreId) not found in this journal.');
        }
        return $genreId;
    }

    public static function uploadFile(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $stageName = (string) $ctx->arg('fileStage');
        $fileStage = in_array($stageName, self::UPLOAD_STAGES, true) ? self::fileStageId($stageName) : null;
        if ($fileStage === null) {
            throw ToolError::invalid('invalid_argument', '"fileStage" must be one of: ' . implode(', ', self::UPLOAD_STAGES) . '.');
        }
        if (!in_array($fileStage, self::allowedStages($ctx, $submission, SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_MODIFY), true)) {
            throw ToolError::denied('file_stage_not_allowed', 'The account may not upload to this file stage of the submission.');
        }
        $fileName = self::safeFileName($ctx->requireString('fileName'));
        $params = ['fileStage' => $fileStage, 'genreId' => self::genreId($ctx)];
        $round = null;
        if (in_array($fileStage, Repo::submissionFile()->reviewFileStages, true)) {
            $stageId = in_array($fileStage, [SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE, SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION], true) ? WORKFLOW_STAGE_ID_INTERNAL_REVIEW : WORKFLOW_STAGE_ID_EXTERNAL_REVIEW;
            $round = ReviewTools::reviewRound($submission, $ctx->intArg('reviewRoundId'), $stageId);
            if ((int) $round->getStageId() !== $stageId) {
                throw ToolError::invalid('invalid_review_round', 'The review round does not belong to the stage of this file.');
            }
            $params['assocType'] = Application::ASSOC_TYPE_REVIEW_ROUND;
            $params['assocId'] = $round->getId();
        }
        $size = (int) floor(strlen((string) $ctx->arg('contentBase64')) * 3 / 4);
        $plan = ['fileStage' => $stageName, 'fileName' => $fileName, 'approximateBytes' => $size, 'genreId' => $params['genreId'], 'reviewRoundId' => $round?->getId()];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Upload {$fileName} to {$stageName} of submission {$submission->getId()}.", $plan);
        }
        $id = self::store($ctx, $submission, (string) $ctx->arg('contentBase64'), $fileName, array_filter($params, fn ($v) => $v !== null));
        return ['applied' => true, 'file' => self::fileSummary(Repo::submissionFile()->get($id))];
    }

    public static function createGalley(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = PublicationTools::publication($ctx, $submission);
        $ctx->session->requireStageRole($context, $submission, WORKFLOW_STAGE_ID_PRODUCTION, ToolRegistry::EDITORS, 'Creating galleys');
        if (!Repo::submission()->canEditRepresentations($publication, $ctx->session->user)) {
            throw ToolError::denied('cannot_edit_galleys', 'The account may not change the galleys of this version (published, or no permission).');
        }
        $label = trim($ctx->requireString('label'));
        $locale = (string) ($ctx->arg('locale') ?: $submission->getData('locale'));
        $remote = trim((string) $ctx->arg('urlRemote', ''));
        $hasFile = $ctx->arg('contentBase64') !== null;
        if ($hasFile === ($remote !== '')) {
            throw ToolError::invalid('invalid_argument', 'Pass either fileName + contentBase64 or urlRemote.');
        }
        if ($remote !== '' && !filter_var($remote, FILTER_VALIDATE_URL)) {
            throw ToolError::invalid('invalid_argument', '"urlRemote" must be a URL.');
        }
        $fileName = $hasFile ? self::safeFileName($ctx->requireString('fileName')) : null;
        $genreId = $hasFile ? self::genreId($ctx, self::articleGenreId($context->getId())) : null;
        $plan = ['publicationId' => $publication->getId(), 'label' => $label, 'locale' => $locale, 'file' => $fileName, 'urlRemote' => $remote ?: null, 'genreId' => $genreId];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Add the galley \"{$label}\" to submission {$submission->getId()}.", $plan);
        }

        $galley = Repo::galley()->newDataObject([
            'publicationId' => $publication->getId(),
            'label' => $label,
            'locale' => $locale,
            'urlRemote' => $remote ?: null,
        ]);
        $galleyId = Repo::galley()->add($galley);
        $fileId = null;
        if ($hasFile) {
            $fileId = self::store($ctx, $submission, (string) $ctx->arg('contentBase64'), $fileName, [
                'fileStage' => SubmissionFile::SUBMISSION_FILE_PROOF,
                'assocType' => Application::ASSOC_TYPE_REPRESENTATION,
                'assocId' => $galleyId,
                'genreId' => $genreId,
            ]);
            Repo::galley()->edit(Repo::galley()->get($galleyId), ['submissionFileId' => $fileId]);
        }
        return ['applied' => true, 'galleyId' => $galleyId, 'fileId' => $fileId] + $plan;
    }

    /** The "Article Text" genre (the main document), used for galleys by default. */
    protected static function articleGenreId(int $contextId): ?int
    {
        $genreDao = DAORegistry::getDAO('GenreDAO'); /** @var \PKP\submission\GenreDAO $genreDao */
        $genre = $genreDao->getByKey('SUBMISSION', $contextId);
        return $genre?->getId();
    }
}
