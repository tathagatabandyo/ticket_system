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
     */
    public function ingest(RagDocument $document): void
    {
        $document->update(['status' => 'processing']);

        try {
            // 1. Get the stored file
            $localPath = Storage::disk('local')->path($document->file_path);

            if (! file_exists($localPath)) {
                throw new RuntimeException("Stored file not found: {$document->file_path}");
            }

            // 2. Extract text
            $file = new \Symfony\Component\HttpFoundation\File\File($localPath);
            $text = $this->extractFromPath($localPath, $document->file_type);

            if (empty(trim($text))) {
                throw new RuntimeException('No text could be extracted from the document.');
            }

            // 3. Chunk the text
            $chunkSize    = config('ai.rag.chunk_size', 2000);
            $chunkOverlap = config('ai.rag.chunk_overlap', 100);
            $chunker      = new TextChunker($chunkSize, $chunkOverlap);

            $chunks = $chunker->chunk($text, [
                'document_name' => $document->name,
                'document_id'   => $document->id,
            ]);

            if (empty($chunks)) {
                throw new RuntimeException('Document produced no text chunks.');
            }

            // 4. Delete old chunks (re-indexing)
            $document->chunks()->delete();

            // 5. Embed + store in batches of 10
            $batchSize  = 10;
            $batches    = array_chunk($chunks, $batchSize);
            $totalCount = 0;
            $dims       = config('ai.rag.embedding_dimensions', 1024);

            foreach ($batches as $batch) {
                $texts = array_column($batch, 'content');

                // Generate embeddings via laravel/ai Ollama provider
                $response = Embeddings::for($texts)
                    ->dimensions($dims)
                    ->generate(Lab::Ollama, config('ai.default_embedding_model', 'qwen3-embedding:0.6b'));

                $embeddingsData = $response->embeddings; // array<int, array<float>>

                foreach ($batch as $i => $chunk) {
                    $embedding = $embeddingsData[$i] ?? null;

                    if (! $embedding) {
                        Log::warning("Missing embedding for chunk {$i} in document {$document->id}");
                        continue;
                    }

                    $chunkRecord = RagChunk::create([
                        'rag_document_id' => $document->id,
                        'rag_agent_id'    => $document->rag_agent_id,
                        'content'         => $chunk['content'],
                        'chunk_index'     => $chunk['index'],
                        'metadata'        => $chunk['metadata'],
                        'embedding'       => $embedding, // array will be cast correctly
                    ]);

                    $totalCount++;
                }
            }

            $document->update([
                'status'      => 'indexed',
                'chunk_count' => $totalCount,
            ]);

        } catch (\Throwable $e) {
            Log::error("RAG ingest failed for document {$document->id}: " . $e->getMessage());

            $document->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Extract text from a file path using the appropriate method.
     */
    private function extractFromPath(string $localPath, string $fileType): string
    {
        return match ($fileType) {
            'txt', 'md'    => file_get_contents($localPath),
            'csv'          => $this->extractCsvFromPath($localPath),
            'json'         => $this->extractJsonFromPath($localPath),
            'html', 'htm'  => html_entity_decode(strip_tags(file_get_contents($localPath)), ENT_QUOTES | ENT_HTML5),
            'pdf'          => $this->extractPdfFromPath($localPath),
            'docx', 'doc'  => $this->extractDocxFromPath($localPath),
            default        => file_get_contents($localPath),
        };
    }

    private function extractCsvFromPath(string $path): string
    {
        $handle  = fopen($path, 'r');
        $lines   = [];
        $headers = null;

        while (($row = fgetcsv($handle)) !== false) {
            if ($headers === null) {
                $headers = $row;
                $lines[] = implode(' | ', $headers);
                continue;
            }
            $pairs = [];
            foreach ($headers as $i => $header) {
                $value = $row[$i] ?? '';
                if ($value !== '') {
                    $pairs[] = "{$header}: {$value}";
                }
            }
            $lines[] = implode(', ', $pairs);
        }

        fclose($handle);

        return implode("\n", $lines);
    }

    private function extractJsonFromPath(string $path): string
    {
        $content = file_get_contents($path);
        $data    = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $content;
        }

        return json_encode($data, JSON_PRETTY_PRINT);
    }

    private function extractDocxFromPath(string $path): string
    {
        $phpWord  = \PhpOffice\PhpWord\IOFactory::load($path);
        $parts    = [];

        foreach ($phpWord->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if (method_exists($element, 'getText')) {
                    $parts[] = $element->getText();
                }
            }
        }

        return implode("\n", array_filter($parts));
    }

    /**
     * Extract PDF text using pdftotext (poppler) for proper word spacing.
     * Falls back to smalot/pdfparser if pdftotext is not available.
     */
    private function extractPdfFromPath(string $path): string
    {
        $bin = $this->findPdftotext();

        if ($bin) {
            $escapedPath = escapeshellarg($path);
            $text = shell_exec("{$bin} -layout -nopgbrk {$escapedPath} -");

            if (!empty(trim($text ?? ''))) {
                return $this->cleanPdfText($text);
            }
        }

        // Fallback
        $text = (new \Smalot\PdfParser\Parser)->parseFile($path)->getText();

        if (empty(trim($text))) {
            throw new RuntimeException('PDF appears to be scanned/image-only and cannot be extracted as text.');
        }

        return $text;
    }

    private function findPdftotext(): ?string
    {
        foreach (['/opt/homebrew/bin/pdftotext', '/usr/local/bin/pdftotext', '/usr/bin/pdftotext'] as $bin) {
            if (is_executable($bin)) {
                return $bin;
            }
        }

        $fromPath = trim(shell_exec('which pdftotext 2>/dev/null') ?? '');

        return ($fromPath && is_executable($fromPath)) ? $fromPath : null;
    }

    private function cleanPdfText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/\n{4,}/', "\n\n", $text);
        $text = implode("\n", array_map('rtrim', explode("\n", $text)));

        return trim($text);
    }
}
