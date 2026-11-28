<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/OjsbrSearchBridge.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OjsbrSearchBridge
 *
 * @brief ojsbrSearch: searching published articles with the plugin's full-text index, the
 *  state of the index and its last 24 hours, and rebuilding, indexing one article or clearing
 *  the result cache.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

use APP\facades\Repo;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolContext;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\ojsbrMcp\classes\mcp\ToolError;
use APP\plugins\generic\ojsbrMcp\classes\tools\Formatter;
use APP\plugins\generic\ojsbrMcp\classes\tools\ToolRegistry;

class OjsbrSearchBridge extends Bridge
{
    public const NS = 'APP\\plugins\\generic\\ojsbrSearch\\classes\\';

    public function folder(): string
    {
        return 'ojsbrSearch';
    }

    public function settings(): array
    {
        $w = fn ($f) => ['type' => 'string', 'description' => "Ranking weight of {$f} (0-100)."];
        return [
            'weightTitle' => $w('title'), 'weightKeyword' => $w('keywords'), 'weightAuthors' => $w('authors'), 'weightAbstract' => $w('abstract'), 'weightTerms' => $w('index terms'),
            'maxResults' => ['type' => 'int', 'description' => 'Most results a search returns (20-2000).'],
            'cacheHours' => ['type' => 'int', 'description' => 'Hours a result stays cached (1-168).'],
            'maxSeconds' => ['type' => 'string', 'description' => 'Time limit of a search in seconds (0.2-30).'],
            'slotsAnonymous' => ['type' => 'int', 'description' => 'Searches at once for visitors (1-64).'],
            'slotsUser' => ['type' => 'int', 'description' => 'Searches at once for logged-in users (1-128).'],
            'maxTerms' => ['type' => 'int', 'description' => 'Most words of a query (1-20).'],
        ];
    }

    public function tools(): array
    {
        return [
            new ToolDefinition(
                'search_articles',
                'Search published articles',
                'ojsbrSearch: search the published articles of the journal (titles, abstracts, authors, keywords, subjects), ranked by relevance, accent-insensitive, with AND/OR/NOT and "phrases".',
                'ojsbr',
                ['properties' => [
                    'query' => ['type' => 'string'],
                    'publishedFrom' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
                    'publishedTo' => ['type' => 'string'],
                    'orderBy' => ['type' => 'string', 'enum' => ['score', 'publicationDate', 'title', 'authors']],
                    'orderDirection' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                    'page' => ['type' => 'integer', 'minimum' => 1],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ], 'required' => ['query']],
                ToolRegistry::EDITORS,
                fn (ToolContext $ctx, array $args) => $this->search($ctx),
            ),
            new ToolDefinition(
                'search_index_status',
                'Search index status',
                'ojsbrSearch: whether the index is ready or being built, how many published articles it holds against the journal\'s total, articles missing from it, and the last 24 hours (searches, cache hits, slow, refused, failed).',
                'ojsbr',
                ['properties' => []],
                ToolRegistry::MANAGERS,
                fn (ToolContext $ctx, array $args) => $this->status($ctx),
            ),
            new ToolDefinition(
                'search_index_rebuild',
                'Rebuild search index',
                'ojsbrSearch: rebuild the index of the journal (scheduled and run by the plugin\'s task), or index one article now (submissionId), or clear the result cache (clearCache).',
                'ojsbr',
                ['properties' => [
                    'submissionId' => ['type' => 'integer', 'description' => 'Index only this published article, now.'],
                    'clearCache' => ['type' => 'boolean', 'description' => 'Only clear the cached results.'],
                ]],
                ToolRegistry::MANAGERS,
                fn (ToolContext $ctx, array $args) => $this->rebuild($ctx),
                write: true,
            ),
        ];
    }

    public function search(ToolContext $ctx): array
    {
        $engineClass = $this->requireClass(self::NS . 'Engine');
        $context = $ctx->context();
        $query = trim($ctx->requireString('query'));
        $count = min(100, max(1, $ctx->intArg('count', 20)));
        $page = max(1, $ctx->intArg('page', 1));
        $plugin = $this->plugin();
        $engine = new $engineClass($plugin->parser($context->getId()), $context->getId());
        $result = $engine->search([$context->getId()], ['' => mb_substr($query, 0, 300)], $ctx->arg('publishedFrom') ?: null, $ctx->arg('publishedTo') ?: null,
            (string) $ctx->arg('orderBy', 'score'), (string) $ctx->arg('orderDirection', 'desc'), [], $page, $count, false, true, false);
        $items = [];
        foreach ($result->ids as $id) {
            $submission = Repo::submission()->get((int) $id);
            if ($submission) {
                $publication = $submission->getCurrentPublication();
                $items[] = [
                    'submissionId' => $submission->getId(),
                    'title' => Formatter::localized($publication->getData('title'), $submission->getData('locale')),
                    'authors' => implode('; ', array_map(fn ($a) => $a->getFullName(false), iterator_to_array($publication->getData('authors') ?? []))),
                    'datePublished' => $publication->getData('datePublished'),
                    'doi' => $publication->getDoi(),
                ];
            }
        }
        return array_filter(['query' => $query, 'total' => $result->total, 'page' => $page, 'message' => $result->message ?: null, 'items' => $items], fn ($v) => $v !== null);
    }

    public function status(ToolContext $ctx): array
    {
        $this->requireClass(self::NS . 'Builder');
        $id = $ctx->context()->getId();
        $builder = self::NS . 'Builder';
        $state = self::NS . 'State';
        $app = self::NS . 'App';
        $log = self::NS . 'SearchLog';
        $missing = $builder::missing($id, 50);
        return [
            'status' => $state::status($id) ?? 'not built',
            'building' => $builder::inProgress($id),
            'publishedArticles' => $app::visibleCount($id),
            'missingFromIndex' => count($missing),
            'missingSample' => array_slice($missing, 0, 20),
            'last24h' => $log::summary($id),
        ];
    }

    public function rebuild(ToolContext $ctx): array
    {
        $this->requireClass(self::NS . 'Builder');
        $id = $ctx->context()->getId();
        if ($ctx->boolArg('clearCache')) {
            if (!$ctx->confirmed()) {
                return $ctx->preview('Clear the cached search results of the journal.', []);
            }
            return ['applied' => true, 'cleared' => (self::NS . 'Cache')::clear($id)];
        }
        if ($submissionId = $ctx->intArg('submissionId')) {
            $submission = Repo::submission()->get($submissionId);
            if (!$submission || (int) $submission->getData('contextId') !== $id) {
                throw ToolError::notFound('Submission');
            }
            if (!$ctx->confirmed()) {
                return $ctx->preview("Index submission {$submissionId} now.", []);
            }
            $indexer = self::NS . 'Indexer';
            return ['applied' => true, 'submissionId' => $submissionId, 'result' => (new $indexer())->index($submissionId)];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Rebuild the search index of the journal; the plugin\'s task builds it in the background and the core search answers meanwhile.', []);
        }
        (self::NS . 'Builder')::start($id);
        return ['applied' => true, 'status' => 'rebuild scheduled'];
    }
}
