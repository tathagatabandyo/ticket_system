<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessRagDocument;
use App\Models\RagAgent;
use App\Models\RagDocument;
use App\Services\RagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class RagDocumentController extends Controller
{
    public function __construct(private readonly RagService $ragService) {}

    /**
     * List documents for an agent.
     */
    public function index(Request $request, RagAgent $agent): JsonResponse
    {
        $this->ensureOwns($request, $agent);

        $documents = $agent->documents()
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (RagDocument $doc) => $this->formatDocument($doc));

        return $this->success('Documents retrieved.', ['documents' => $documents]);
    }

    /**
     * Upload and queue a document for indexing.
     */
    public function store(Request $request, RagAgent $agent): JsonResponse
    {
        $this->ensureOwns($request, $agent);

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:' . (config('ai.rag.max_file_size_mb', 50) * 1024),
                'mimetypes:text/plain,text/csv,text/html,application/json,application/pdf,'
                    . 'application/vnd.openxmlformats-officedocument.wordprocessingml.document,'
                    . 'application/msword,text/markdown',
            ],
        ]);

        $document = $this->ragService->storeDocument($request->file('file'), $agent);

        ProcessRagDocument::dispatch($document);

        return $this->success('Document uploaded and queued for indexing.', [
            'document' => $this->formatDocument($document),
        ], 201);
    }

    /**
     * Get the status/details of a specific document.
     */
    public function status(Request $request, RagAgent $agent, RagDocument $document): JsonResponse
    {
        $this->ensureOwns($request, $agent);
        $this->ensureDocumentBelongsToAgent($document, $agent);

        return $this->success('Document status.', [
            'document' => $this->formatDocument($document->fresh()),
        ]);
    }

    /**
     * Delete a document and all its chunks.
     */
    public function destroy(Request $request, RagAgent $agent, RagDocument $document): JsonResponse
    {
        $this->ensureOwns($request, $agent);
        $this->ensureDocumentBelongsToAgent($document, $agent);

        // Remove chunks
        $document->chunks()->delete();

        // Remove stored file
        Storage::disk('local')->delete($document->file_path);

        $document->delete();

        return $this->success('Document deleted.');
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function formatDocument(RagDocument $doc): array
    {
        $percent = $doc->total_chunks
            ? (int) round(($doc->chunks_processed / max($doc->total_chunks, 1)) * 100)
            : null;

        return [
            'id'               => $doc->id,
            'name'             => $doc->name,
            'file_type'        => $doc->file_type,
            'size_bytes'       => $doc->size_bytes,
            'size_human'       => $doc->formatted_size,
            'chunk_count'      => $doc->chunk_count,
            'total_chunks'     => $doc->total_chunks,
            'chunks_processed' => $doc->chunks_processed,
            'progress_percent' => $percent,
            'status'           => $doc->status,
            'error'            => $doc->error_message,
            'created_at'       => $doc->created_at->toISOString(),
        ];
    }

    private function ensureOwns(Request $request, RagAgent $agent): void
    {
        if ($agent->user_id !== $request->user()->id) {
            abort(404, 'Not found.');
        }
    }

    private function ensureDocumentBelongsToAgent(RagDocument $document, RagAgent $agent): void
    {
        if ($document->rag_agent_id !== $agent->id) {
            abort(404, 'Document not found.');
        }
    }
}
