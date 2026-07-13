<?php

namespace App\Services;

use App\Models\RagAgent;
use App\Models\RagChunk;
use App\Models\RagDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Enums\Lab;
use RuntimeException;

class RagService
{
    public function __construct(
        private readonly DocumentTextExtractor $extractor,
        private readonly TextChunker           $chunker,
    ) {}

    /**
     * Store the file and create a RagDocument record (status: pending).
     * Actual embedding is done by ProcessRagDocument job.
     */
    public function storeDocument(UploadedFile $file, RagAgent $agent): RagDocument
    {
        $path = $file->store('rag-documents', 'local');

        if (! $path) {
            throw new RuntimeException('Unable to store the document.');
        }

        return RagDocument::create([
            'rag_agent_id' => $agent->id,
            'user_id'      => $agent->user_id,
            'name'         => $file->getClientOriginalName(),
            'file_path'    => $path,
            'file_type'    => strtolower($file->getClientOriginalExtension()),
            'size_bytes'   => $file->getSize(),
            'status'       => 'pending',
        ]);
    }

    /**
     * Ingest a document: extract text → chunk → embed → store in rag_chunks.
     * Called from the ProcessRagDocument job.
     *
     * Resumable: chunks already embedded in a prior (failed/retried) attempt
     * are detected by (chunk_index, content_hash) and are not re-embedded,
     * so a retry after a partial failure doesn't waste Ollama calls redoing
     * work that already succeeded.
     */
    public function ingest(RagDocument $document): void
    {
        $document->update(['status' => 'processing']);

        try {
            $chunks = $this->extractAndChunk($document);

            $document->update(['total_chunks' => count($chunks)]);

            [$toEmbed, $alreadyDone] = $this->partitionChunksToEmbed($document, $chunks);

            $totalCount = $alreadyDone;
            $document->update(['chunks_processed' => $totalCount]);

            $totalCount = $this->embedAndStoreChunks($document, $toEmbed, $totalCount);

            // Clean up any stale chunks left over from a previous, longer
            // version of this document (e.g. a re-upload that produced fewer
            // chunks than before).
            $document->chunks()->where('chunk_index', '>=', count($chunks))->delete();

            $document->update([
                'status'      => 'indexed',
                'chunk_count' => $totalCount,
            ]);

        } catch (\Throwable $e) {
            Log::error('rag.ingest.failed', [
                'document_id' => $document->id,
                'error'       => $e->getMessage(),
            ]);

            $document->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Extract text from the stored file and split it into chunks, each
     * tagged with a content hash so retries can detect unchanged chunks.
     *
     * @return array<int, array{content: string, index: int, metadata: array}>
     */
    private function extractAndChunk(RagDocument $document): array
    {
        $localPath = Storage::disk('local')->path($document->file_path);

        if (! file_exists($localPath)) {
            throw new RuntimeException("Stored file not found: {$document->file_path}");
        }

        $text = $this->extractor->extract($localPath, $document->file_type);

        if (empty(trim($text))) {
            throw new RuntimeException('No text could be extracted from the document.');
        }

        $chunks = $this->chunker->chunk($text, [
            'document_name' => $document->name,
            'document_id'   => $document->id,
        ]);

        if (empty($chunks)) {
            throw new RuntimeException('Document produced no text chunks.');
        }

        return self::tagWithContentHash($chunks);
    }

    /**
     * Tag every chunk with a content hash so we can tell, on retry, whether
     * a chunk at a given index was already embedded with the exact same
     * content (skip it) or has changed/is new (embed it).
     *
     * @param  array<int, array{content: string, index: int, metadata: array}>  $chunks
     * @return array<int, array{content: string, index: int, metadata: array}>
     */
    private static function tagWithContentHash(array $chunks): array
    {
        foreach ($chunks as &$chunk) {
            $chunk['metadata']['content_hash'] = hash('xxh128', $chunk['content']);
        }

        return $chunks;
    }

    /**
     * Split freshly-produced chunks into those already embedded from a prior
     * attempt (same index + content hash — skip) and those that need
     * embedding (new index, or same index with changed content). Stale rows
     * whose content changed are deleted here so they get replaced below.
     *
     * @param  array<int, array{content: string, index: int, metadata: array}>  $chunks
     * @return array{0: array<int, array{content: string, index: int, metadata: array}>, 1: int}
     */
    private function partitionChunksToEmbed(RagDocument $document, array $chunks): array
    {
        $existingByIndex = $document->chunks()
            ->get(['chunk_index', 'metadata'])
            ->keyBy('chunk_index');

        $toEmbed = [];
        $alreadyDone = 0;

        foreach ($chunks as $chunk) {
            $existing = $existingByIndex->get($chunk['index']);
            $existingHash = $existing?->metadata['content_hash'] ?? null;

            if ($existing !== null && $existingHash === $chunk['metadata']['content_hash']) {
                $alreadyDone++;
                continue;
            }

            if ($existing !== null) {
                $document->chunks()->where('chunk_index', $chunk['index'])->delete();
            }

            $toEmbed[] = $chunk;
        }

        return [$toEmbed, $alreadyDone];
    }

    /**
     * Embed the given chunks in batches and persist them as RagChunk rows,
     * updating chunks_processed on the document after each batch.
     *
     * @param  array<int, array{content: string, index: int, metadata: array}>  $toEmbed
     */
    private function embedAndStoreChunks(RagDocument $document, array $toEmbed, int $totalCount): int
    {
        $batchSize = 10;
        $dims      = config('ai.rag.embedding_dimensions', 1024);

        foreach (array_chunk($toEmbed, $batchSize) as $batch) {
            $totalCount = $this->embedAndStoreBatch($document, $batch, $dims, $totalCount);
            $document->update(['chunks_processed' => $totalCount]);
        }

        return $totalCount;
    }

    /**
     * @param  array<int, array{content: string, index: int, metadata: array}>  $batch
     */
    private function embedAndStoreBatch(RagDocument $document, array $batch, int $dims, int $totalCount): int
    {
        $texts = array_column($batch, 'content');

        $response = Embeddings::for($texts)
            ->dimensions($dims)
            ->generate(Lab::Ollama, config('ai.default_embedding_model', 'qwen3-embedding:0.6b'));

        $embeddingsData = $response->embeddings; // array<int, array<float>>

        if (count($embeddingsData) !== count($texts)) {
            throw new RuntimeException(sprintf(
                'Embedding count mismatch for document %d: expected %d, got %d.',
                $document->id,
                count($texts),
                count($embeddingsData),
            ));
        }

        foreach ($batch as $i => $chunk) {
            $embedding = $embeddingsData[$i] ?? null;

            if (! $embedding) {
                Log::warning('rag.ingest.missing_embedding', [
                    'document_id' => $document->id,
                    'chunk_index' => $chunk['index'],
                ]);
                continue;
            }

            RagChunk::create([
                'rag_document_id' => $document->id,
                'rag_agent_id'    => $document->rag_agent_id,
                'content'         => $chunk['content'],
                'chunk_index'     => $chunk['index'],
                'metadata'        => $chunk['metadata'],
                'embedding'       => $embedding, // array will be cast correctly
            ]);

            $totalCount++;
        }

        return $totalCount;
    }
}
