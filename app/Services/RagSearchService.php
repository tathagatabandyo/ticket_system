<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Enums\Lab;

class RagSearchService
{
    private bool $lastEmbedWasCacheHit = false;

    /**
     * Find the top-K most relevant chunks for a query within a specific agent's
     * knowledge base.
     *
     * Retrieval pipeline (Ollama-only, no external reranking API, no Redis
     * dependency):
     *  1. Embed the query (optionally cached).
     *  2. Fetch a larger-than-topK candidate pool via pgvector cosine search.
     *  3. Fetch a second candidate pool via Postgres full-text search.
     *  4. Fuse both rankings with Reciprocal Rank Fusion (RRF).
     *  5. Apply Maximal Marginal Relevance (MMR) over the fused pool in pure
     *     PHP to reduce near-duplicate chunks and increase context diversity.
     *
     * Both the hybrid-fusion and MMR steps are feature-flagged
     * (ai.rag.hybrid_search_enabled / ai.rag.mmr_enabled) so either can be
     * disabled via config alone.
     *
     * @return array<int, array{id: int, content: string, chunk_index: int, similarity: float, document_name: string, document_id: int, metadata: array}>
     */
    public function search(string $query, int $agentId, ?int $topK = null): array
    {
        $startedAt = microtime(true);

        $topK = $topK ?? (int) config('ai.rag.top_k', 5);
        $fetchN = max($topK * 4, 20);

        $this->lastEmbedWasCacheHit = false;
        $vector = $this->embedQueryCached($query);

        $vectorCandidates = $this->fetchVectorCandidates($vector, $agentId, $fetchN);

        $candidates = $vectorCandidates;

        if (config('ai.rag.hybrid_search_enabled', true)) {
            $fullTextCandidates = $this->fetchFullTextCandidates($query, $agentId, $fetchN, $vector);

            if (! empty($fullTextCandidates)) {
                $candidates = $this->fuseWithRrf($vectorCandidates, $fullTextCandidates);
            }
        }

        if (config('ai.rag.mmr_enabled', true)) {
            $candidates = $this->applyMmr($candidates, $topK);
        } else {
            $candidates = array_slice($candidates, 0, $topK);
        }

        Log::info('rag.search.completed', [
            'agent_id'        => $agentId,
            'query_length'    => mb_strlen($query),
            'candidate_count' => count($candidates),
            'cache_hit'       => $this->lastEmbedWasCacheHit,
            'duration_ms'     => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return array_map(fn ($row) => [
            'id'            => $row['id'],
            'content'       => $row['content'],
            'chunk_index'   => $row['chunk_index'],
            // Always report the underlying vector cosine similarity (not the
            // RRF fusion score, which is rank-based and has a compressed
            // range that isn't meaningful to show a user).
            'similarity'    => round((float) $row['relevance'], 4),
            'document_name' => $row['document_name'],
            'document_id'   => $row['document_id'],
            'metadata'      => $row['metadata'],
        ], $candidates);
    }

    /**
     * Embed the query, optionally through a cache keyed by model+query hash.
     * Only query-time embeddings are cached — ingestion-time chunk embeddings
     * are always-unique content and gain nothing from caching. Records
     * whether the result was a cache hit so search() can log it.
     *
     * @return array<int, float>
     */
    private function embedQueryCached(string $query): array
    {
        $model = config('ai.default_embedding_model', 'qwen3-embedding:0.6b');

        if (! config('ai.caching.embeddings.cache', false)) {
            return $this->embedQuery($query, $model);
        }

        $store = config('ai.caching.embeddings.store', 'database');
        $ttl = now()->addMinutes((int) config('ai.caching.embeddings.ttl_minutes', 360));
        $key = 'rag:embed:' . $model . ':' . hash('xxh128', $query);

        $cache = Cache::store($store);
        $this->lastEmbedWasCacheHit = $cache->has($key);

        return $cache->remember($key, $ttl, fn () => $this->embedQuery($query, $model));
    }

    /**
     * @return array<int, float>
     */
    private function embedQuery(string $query, string $model): array
    {
        $dims = config('ai.rag.embedding_dimensions', 1024);

        $response = Embeddings::for([$query])
            ->dimensions($dims)
            ->generate(Lab::Ollama, $model);

        return $response->first();
    }

    /**
     * Fetch the top candidates by pgvector cosine similarity, including the
     * raw embedding (needed for MMR's pairwise similarity computation).
     *
     * @param  array<int, float>  $vector
     * @return array<int, array>
     */
    private function fetchVectorCandidates(array $vector, int $agentId, int $limit): array
    {
        $vecLiteral = '[' . implode(',', $vector) . ']';

        $results = DB::select(
            "SELECT
                rc.id,
                rc.content,
                rc.chunk_index,
                rc.metadata,
                rc.rag_document_id,
                rc.embedding,
                rd.name AS document_name,
                1 - (rc.embedding <=> ?::vector) AS similarity
             FROM rag_chunks rc
             JOIN rag_documents rd ON rd.id = rc.rag_document_id
             WHERE rc.rag_agent_id = ?
               AND rc.embedding IS NOT NULL
             ORDER BY rc.embedding <=> ?::vector
             LIMIT ?",
            [$vecLiteral, $agentId, $vecLiteral, $limit]
        );

        return array_map(fn ($row) => $this->hydrateRow($row, $vector), $results);
    }

    /**
     * Fetch candidates by Postgres full-text search (to_tsvector/ts_rank).
     * Returns an empty array when the query has no meaningful tokens (e.g.
     * all-stopword queries), so callers can skip fusion entirely.
     *
     * @return array<int, array>
     */
    private function fetchFullTextCandidates(string $query, int $agentId, int $limit, array $vector): array
    {
        $results = DB::select(
            "SELECT
                rc.id,
                rc.content,
                rc.chunk_index,
                rc.metadata,
                rc.rag_document_id,
                rc.embedding,
                rd.name AS document_name,
                ts_rank(to_tsvector('english', rc.content), plainto_tsquery('english', ?)) AS rank_score
             FROM rag_chunks rc
             JOIN rag_documents rd ON rd.id = rc.rag_document_id
             WHERE rc.rag_agent_id = ?
               AND to_tsvector('english', rc.content) @@ plainto_tsquery('english', ?)
             ORDER BY ts_rank(to_tsvector('english', rc.content), plainto_tsquery('english', ?)) DESC
             LIMIT ?",
            [$query, $agentId, $query, $query, $limit]
        );

        return array_map(fn ($row) => $this->hydrateRow($row, $vector), $results);
    }

    /**
     * Build a normalized candidate row. `relevance` is always the PHP-computed
     * cosine similarity between the chunk's embedding and the query vector —
     * kept consistent regardless of which search path (vector or full-text)
     * found the candidate, so MMR and the final output always work with a
     * meaningful, full-precision relevance signal rather than a compressed
     * rank-based score.
     *
     * @param  array<int, float>  $queryVector
     */
    private function hydrateRow(object $row, array $queryVector): array
    {
        $embedding = $this->decodeEmbedding($row->embedding);

        return [
            'id'            => $row->id,
            'content'       => $row->content,
            'chunk_index'   => $row->chunk_index,
            'relevance'     => $this->cosineSimilarity($embedding, $queryVector),
            'document_name' => $row->document_name,
            'document_id'   => $row->rag_document_id,
            'metadata'      => json_decode($row->metadata ?? '{}', true),
            'embedding'     => $embedding,
        ];
    }

    /**
     * @return array<int, float>
     */
    private function decodeEmbedding(mixed $embedding): array
    {
        if (is_array($embedding)) {
            return $embedding;
        }

        // Raw DB::select rows return the pgvector column as its string
        // literal form, e.g. "[0.1,0.2,0.3]" — decode it into a float array.
        $trimmed = trim((string) $embedding, '[]');

        return $trimmed === '' ? [] : array_map('floatval', explode(',', $trimmed));
    }

    /**
     * Fuse two ranked candidate lists (by chunk id) with Reciprocal Rank
     * Fusion: 1/(k + rank) per list, summed. A chunk missing from one list
     * simply contributes 0 for that list's term, not a penalty.
     *
     * The fused RRF score is used only to order/select the candidate pool
     * here — each row's `relevance` (cosine similarity to the query) is left
     * untouched, since that's what MMR and the final output should use as
     * the actual relevance signal, not the rank-based fusion score.
     *
     * @param  array<int, array>  $listA
     * @param  array<int, array>  $listB
     * @return array<int, array>
     */
    private function fuseWithRrf(array $listA, array $listB): array
    {
        $k = (int) config('ai.rag.rrf_k', 60);

        $byId = [];
        $scores = [];

        foreach ([$listA, $listB] as $list) {
            foreach (array_values($list) as $rank => $row) {
                $id = $row['id'];
                $byId[$id] ??= $row;
                $scores[$id] = ($scores[$id] ?? 0) + 1 / ($k + $rank + 1);
            }
        }

        $ids = array_keys($scores);
        usort($ids, fn ($a, $b) => $scores[$b] <=> $scores[$a]);

        return array_map(fn ($id) => $byId[$id], $ids);
    }

    /**
     * Select topK candidates via Maximal Marginal Relevance: iteratively pick
     * the candidate maximizing lambda*relevance - (1-lambda)*max(similarity
     * to already-selected), reducing near-duplicate chunks in the final set.
     *
     * @param  array<int, array>  $candidates
     * @return array<int, array>
     */
    private function applyMmr(array $candidates, int $topK): array
    {
        if (empty($candidates)) {
            return [];
        }

        $lambda = (float) config('ai.rag.mmr_lambda', 0.5);
        $maxRelevance = max(array_column($candidates, 'relevance')) ?: 1.0;

        $pool = $candidates;
        $selected = [];

        while (! empty($pool) && count($selected) < $topK) {
            $best = null;
            $bestScore = -INF;
            $bestKey = null;

            foreach ($pool as $key => $candidate) {
                $relevance = $maxRelevance > 0 ? $candidate['relevance'] / $maxRelevance : 0;
                $diversity = $this->maxSimilarityToSelected($candidate, $selected);
                $score = $lambda * $relevance - (1 - $lambda) * $diversity;

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $candidate;
                    $bestKey = $key;
                }
            }

            $selected[] = $best;
            unset($pool[$bestKey]);
        }

        return $selected;
    }

    /**
     * @param  array<int, array>  $selected
     */
    private function maxSimilarityToSelected(array $candidate, array $selected): float
    {
        if (empty($selected)) {
            return 0.0;
        }

        $max = 0.0;
        foreach ($selected as $other) {
            $max = max($max, $this->cosineSimilarity($candidate['embedding'], $other['embedding']));
        }

        return $max;
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     */
    private function cosineSimilarity(array $a, array $b): float
    {
        if (empty($a) || empty($b) || count($a) !== count($b)) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        foreach ($a as $i => $va) {
            $vb = $b[$i];
            $dot += $va * $vb;
            $normA += $va * $va;
            $normB += $vb * $vb;
        }

        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }

    /**
     * Build a context string from retrieved chunks for injection into the agent's system prompt.
     *
     * @param  array<int, array>  $chunks
     */
    public function buildContext(array $chunks): string
    {
        if (empty($chunks)) {
            return 'No relevant documents found.';
        }

        $parts = [];
        foreach ($chunks as $i => $chunk) {
            $sourceNum = $i + 1;
            $docName   = $chunk['document_name'];
            $chunkIdx  = $chunk['chunk_index'];
            $heading   = self::formatHeadingPath($chunk['metadata'] ?? []);
            $label     = $heading !== '' ? "{$docName} > {$heading}" : $docName;

            $parts[] = "[Source {$sourceNum} - {$label} chunk {$chunkIdx}]\n{$chunk['content']}";
        }

        return implode("\n\n---\n\n", $parts);
    }

    /**
     * Format a chunk's heading_path metadata (if present) as "A > B" for
     * inclusion in the citation label. Returns '' when there's no heading
     * path (e.g. non-markdown documents or chunks indexed before Phase 3).
     */
    private static function formatHeadingPath(array $metadata): string
    {
        $path = $metadata['heading_path'] ?? [];

        if (! is_array($path) || empty($path)) {
            return '';
        }

        return implode(' > ', $path);
    }
}
