<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Enums\Lab;

class RagSearchService
{
    /**
     * Find the top-K most similar chunks for a query within a specific agent's knowledge base.
     *
     * @return array<int, array{id: int, content: string, chunk_index: int, similarity: float, document_name: string, document_id: int}>
     */
    public function search(string $query, int $agentId, ?int $topK = null): array
    {
        $topK  = $topK ?? (int) config('ai.rag.top_k', 5);
        $model = config('ai.default_embedding_model', 'qwen3-embedding:0.6b');
        $dims = config('ai.rag.embedding_dimensions', 1024);

        // 1. Embed the query
        $response  = Embeddings::for([$query])
            ->dimensions($dims)
            ->generate(Lab::Ollama, $model);

        $vector    = $response->first();
        $vecLiteral = '[' . implode(',', $vector) . ']';

        // 2. Cosine similarity search using pgvector <=> operator (lower = more similar)
        // 1 - (embedding <=> query) gives similarity in [0,1]
        $results = DB::select(
            "SELECT
                rc.id,
                rc.content,
                rc.chunk_index,
                rc.metadata,
                rc.rag_document_id,
                rd.name AS document_name,
                1 - (rc.embedding <=> ?::vector) AS similarity
             FROM rag_chunks rc
             JOIN rag_documents rd ON rd.id = rc.rag_document_id
             WHERE rc.rag_agent_id = ?
               AND rc.embedding IS NOT NULL
             ORDER BY rc.embedding <=> ?::vector
             LIMIT ?",
            [$vecLiteral, $agentId, $vecLiteral, $topK]
        );

        return array_map(fn ($row) => [
            'id'            => $row->id,
            'content'       => $row->content,
            'chunk_index'   => $row->chunk_index,
            'similarity'    => round((float) $row->similarity, 4),
            'document_name' => $row->document_name,
            'document_id'   => $row->rag_document_id,
            'metadata'      => json_decode($row->metadata ?? '{}', true),
        ], $results);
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
            $sourceNum  = $i + 1;
            $docName    = $chunk['document_name'];
            $chunkIdx   = $chunk['chunk_index'];
            $parts[]    = "[Source {$sourceNum} - {$docName} chunk {$chunkIdx}]\n{$chunk['content']}";
        }

        return implode("\n\n---\n\n", $parts);
    }
}
