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
     *
     * NOTE: if the `database` queue connection is used, its `retry_after` config
     * value must exceed this timeout, or a still-running job can be picked up by
     * a second worker before this one finishes. See .env.example (DB_QUEUE_RETRY_AFTER).
     */
    public const TIMEOUT_SECONDS = 600;

    public int $timeout = self::TIMEOUT_SECONDS;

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
     * Backoff (seconds) between retry attempts.
     */
    public function backoff(): array
    {
        return [30, 90];
    }

    /**
     * Hard ceiling on retries regardless of $tries.
     */
    public function retryUntil(): \DateTime
    {
        return now()->addHours(2);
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
