<?php

namespace App\Providers;

use App\Services\TextChunker;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TextChunker::class, fn () => new TextChunker(
            (int) config('ai.rag.chunk_size', 2000),
            (int) config('ai.rag.chunk_overlap', 100),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->warnIfQueueRetryAfterTooShort();
        $this->registerRateLimiters();
    }

    /**
     * Named rate limiters for the RAG chat and upload endpoints, which each
     * trigger expensive Ollama/embedding work with no other throttling in
     * place. Applied per-route in routes/api.php, not group-wide.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('rag-chat', fn (Request $request) => Limit::perMinute(20)->by(
            $request->user()?->id ?: $request->ip()
        ));

        RateLimiter::for('rag-upload', fn (Request $request) => Limit::perMinute(10)->by(
            $request->user()?->id ?: $request->ip()
        ));
    }

    /**
     * A still-running RAG ingest job can be picked up by a second worker if the
     * `database` queue connection's retry_after is shorter than the job's own
     * timeout. Warn loudly at boot rather than let it fail silently in production.
     */
    private function warnIfQueueRetryAfterTooShort(): void
    {
        if (config('queue.default') !== 'database') {
            return;
        }

        $retryAfter = (int) config('queue.connections.database.retry_after', 90);

        if ($retryAfter < \App\Jobs\ProcessRagDocument::TIMEOUT_SECONDS) {
            \Illuminate\Support\Facades\Log::warning('rag.queue.retry_after_too_short', [
                'retry_after'    => $retryAfter,
                'job_timeout'    => \App\Jobs\ProcessRagDocument::TIMEOUT_SECONDS,
                'recommendation' => 'Set DB_QUEUE_RETRY_AFTER above the job timeout to avoid duplicate processing.',
            ]);
        }
    }
}
