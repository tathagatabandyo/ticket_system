<?php

namespace App\Http\Controllers;

use App\Ai\Agents\DocumentRagAgent;
use App\Models\RagAgent;
use App\Models\RagMessage;
use App\Services\RagSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Streaming\Events\Error as AiStreamError;
use Laravel\Ai\Streaming\Events\TextDelta;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RagChatController extends Controller
{
    public function __construct(private readonly RagSearchService $searchService) {}

    /**
     * Return the chat history stored in the database for this agent.
     */
    public function history(Request $request, RagAgent $agent): JsonResponse
    {
        $this->ensureOwns($request, $agent);

        $messages = RagMessage::where('rag_agent_id', $agent->id)
            ->orderBy('id', 'asc')
            ->get(['role', 'content', 'sources', 'incomplete']);

        return $this->success('History retrieved.', ['messages' => $messages]);
    }

    /**
     * Stream a chat response using SSE (Server-Sent Events).
     */
    public function stream(Request $request, RagAgent $agent): StreamedResponse
    {
        $this->ensureOwns($request, $agent);

        $validated = $request->validate([
            'message' => 'required|string|max:4000',
        ]);

        $userMessage = trim($validated['message']);
        $userId = $request->user()->id;

        // Fetch prior history from DB to pass to the agent
        $priorHistory = RagMessage::where('rag_agent_id', $agent->id)
            ->orderBy('id', 'asc')
            ->get();

        return response()->stream(function () use ($agent, $userId, $userMessage, $priorHistory) {
            $this->runStream($agent, $userId, $userMessage, $priorHistory);
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    /**
     * The full SSE stream body, wrapped in a single try/catch so that ANY
     * exception — not just the embedding/generation calls — always results
     * in an `error` + `done` event pair instead of silently terminating the
     * response and leaving the client's fetch reader hanging.
     */
    private function runStream(RagAgent $agent, int $userId, string $userMessage, $priorHistory): void
    {
        set_time_limit(0);

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $startedAt = microtime(true);
        $fullAssistantText = '';
        $sources = [];
        $assistantSaved = false;
        $aborted = false;

        try {
            RagMessage::create([
                'rag_agent_id' => $agent->id,
                'role'         => 'user',
                'content'      => $userMessage,
            ]);

            if (connection_aborted()) {
                $aborted = true;

                return;
            }

            $chunks = $this->retrieveChunks($agent, $userMessage);

            if (connection_aborted()) {
                $aborted = true;

                return;
            }

            if (empty($chunks)) {
                $this->streamFallback($agent);

                return;
            }

            $context = $this->searchService->buildContext($chunks);
            $model = $agent->model ?: config('ai.default_model', 'minicpm-v4.6');
            $provider = $this->resolveProvider($model);
            $ragAgent = new DocumentRagAgent($context, $priorHistory);

            $this->sse('status', 'Generating answer...');
            $this->heartbeat();

            $fullAssistantText = $this->streamGeneration($ragAgent, $userMessage, $model, $provider);

            if (connection_aborted()) {
                $aborted = true;
            }

            // The provider can end a stream cleanly (no exception, no
            // unrecoverable Error event) while emitting zero TextDelta
            // events — e.g. it burns its token budget without producing
            // visible output. Saving that as a normal empty message would
            // render as a permanently stuck "Thinking..." indicator on the
            // client, since it treats empty content as still-in-progress.
            // Surface it as an explicit error instead.
            if (! $aborted && trim($fullAssistantText) === '') {
                Log::warning('rag.chat.empty_generation', [
                    'agent_id' => $agent->id,
                    'user_id'  => $userId,
                    'model'    => $model,
                ]);

                $fullAssistantText = 'The model did not produce a response. Please try rephrasing your question or asking for less detail.';
                $this->sse('error', $fullAssistantText);
            }

            $sources = $this->buildSources($chunks);
            $this->sseFull('sources', json_encode(['sources' => $sources]));
            $this->sse('done', '');

            RagMessage::create([
                'rag_agent_id' => $agent->id,
                'role'         => 'assistant',
                'content'      => $fullAssistantText,
                'sources'      => $sources,
                'incomplete'   => $aborted,
            ]);
            $assistantSaved = true;
        } catch (\Throwable $e) {
            Log::error('rag.chat.failed', [
                'agent_id'    => $agent->id,
                'user_id'     => $userId,
                'error'       => $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            $this->sse('error', $e->getMessage());

            if (! $assistantSaved && $fullAssistantText !== '') {
                RagMessage::create([
                    'rag_agent_id' => $agent->id,
                    'role'         => 'assistant',
                    'content'      => $fullAssistantText,
                    'sources'      => $sources,
                    'incomplete'   => true,
                ]);
                $assistantSaved = true;
            }

            $this->sse('done', '');
        } finally {
            Log::info('rag.chat.completed', [
                'agent_id'         => $agent->id,
                'user_id'          => $userId,
                'message_length'   => mb_strlen($userMessage),
                'response_length'  => mb_strlen($fullAssistantText),
                'duration_ms'      => (int) round((microtime(true) - $startedAt) * 1000),
                'aborted'          => $aborted,
                'assistant_saved'  => $assistantSaved,
            ]);
        }
    }

    /**
     * Retrieve relevant chunks, emitting status/heartbeat events around the
     * (potentially slow) embedding call.
     */
    private function retrieveChunks(RagAgent $agent, string $userMessage): array
    {
        $this->sse('status', 'Retrieving relevant document chunks...');
        $this->heartbeat();

        return $this->searchService->search($userMessage, $agent->id);
    }

    /**
     * Non-streamed fallback path when the knowledge base has no relevant
     * (or no) documents at all.
     */
    private function streamFallback(RagAgent $agent): void
    {
        $hasDocuments = $agent->documents()->exists();

        if ($hasDocuments) {
            $fallbackMsg = 'The uploaded documents do not contain enough information to answer that question.';
            $this->sse('status', 'No relevant chunks found in documents.');
        } else {
            $fallbackMsg = 'You haven\'t uploaded any documents yet. Please add some files to the Knowledge Base first.';
            $this->sse('status', 'Knowledge base is empty.');
        }

        $this->sse('chunk', $fallbackMsg);
        $this->sseFull('sources', json_encode(['sources' => []]));
        $this->sse('done', '');

        RagMessage::create([
            'rag_agent_id' => $agent->id,
            'role'         => 'assistant',
            'content'      => $fallbackMsg,
            'sources'      => [],
        ]);
    }

    /**
     * Resolve which Lab provider a given model should be called through,
     * based on the `provider` key recorded for it in ai.available_models.
     * Falls back to Ollama if the model isn't in that list (e.g. a legacy
     * agent whose model predates this config) so existing agents keep
     * working unchanged.
     */
    private function resolveProvider(string $model): Lab
    {
        $entry = collect(config('ai.available_models', []))
            ->firstWhere('value', $model);

        $providerValue = $entry['provider'] ?? 'ollama';

        return Lab::tryFrom($providerValue) ?? Lab::Ollama;
    }

    /**
     * Stream the LLM generation, relaying TextDelta events as SSE chunks and
     * handling the laravel/ai Error stream event (previously silently
     * ignored — a mid-stream provider error would just vanish).
     */
    private function streamGeneration(DocumentRagAgent $ragAgent, string $userMessage, string $model, Lab $provider = Lab::Ollama): string
    {
        $fullAssistantText = '';

        $streamResponse = $ragAgent->stream(
            prompt:   $userMessage,
            provider: $provider,
            model:    $model,
            timeout:  120,
        );

        foreach ($streamResponse as $event) {
            if (connection_aborted()) {
                break;
            }

            if ($event instanceof TextDelta) {
                $text = $event->delta ?? '';
                if ($text !== '') {
                    $fullAssistantText .= $text;
                    $this->sse('chunk', $text);
                }
            } elseif ($event instanceof AiStreamError) {
                $this->sse('error', 'Generation error: ' . $event->message);
                if (! $event->recoverable) {
                    break;
                }
            }
        }

        return $fullAssistantText;
    }

    /**
     * @param  array<int, array>  $chunks
     */
    private function buildSources(array $chunks): array
    {
        return array_values(array_map(fn ($chunk, $i) => [
            'source_num'    => $i + 1,
            'id'            => $chunk['id'],
            'document_name' => $chunk['document_name'],
            'document_id'   => $chunk['document_id'],
            'chunk_index'   => $chunk['chunk_index'],
            'similarity'    => $chunk['similarity'],
            'content'       => $chunk['content'],
        ], $chunks, array_keys($chunks)));
    }

    /**
     * Clear the conversation history for this agent.
     */
    public function clear(Request $request, RagAgent $agent): JsonResponse
    {
        $this->ensureOwns($request, $agent);

        RagMessage::where('rag_agent_id', $agent->id)->delete();

        return $this->success('Conversation cleared.');
    }

    // ─── SSE helpers ──────────────────────────────────────────────────────────

    private function sse(string $event, string $text): void
    {
        echo "event: {$event}\n";
        echo 'data: ' . json_encode(['text' => $text]) . "\n\n";
        flush();
    }

    private function sseFull(string $event, string $rawData): void
    {
        echo "event: {$event}\n";
        echo "data: {$rawData}\n\n";
        flush();
    }

    /**
     * Emit an SSE comment line to keep intermediary buffers/timeouts happy
     * during the (synchronous, blocking) retrieval and generation-startup
     * gaps, where no real event would otherwise be sent for a while.
     */
    private function heartbeat(): void
    {
        echo ": heartbeat\n\n";
        flush();
    }

    // ─── Auth ─────────────────────────────────────────────────────────────────

    private function ensureOwns(Request $request, RagAgent $agent): void
    {
        if ($agent->user_id !== $request->user()->id) {
            abort(404, 'Not found.');
        }
    }
}
