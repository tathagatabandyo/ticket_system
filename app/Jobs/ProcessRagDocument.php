<?php

namespace App\Jobs;

use App\Models\RagDocument;
use App\Services\RagService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessRagDocument implements ShouldQueue
{
    use Queueable, InteractsWithQueue, SerializesModels;

    /**
     * Maximum execution time in seconds (embedding large docs can take a while with Ollama).
     */
    public int $timeout = 600;

    /**
     * Number of retries on failure.
     */
    public int $tries = 2;

    public function __construct(
        public readonly RagDocument $document,
    ) {}

    public function handle(RagService $ragService): void
    {
        $ragService->ingest($this->document);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $e): void
    {
        $this->document->update([
            'status'        => 'failed',
            'error_message' => $e->getMessage(),
        ]);
    }
}
