<?php

namespace App\Http\Controllers;

use App\Ai\Agents\DocumentRagAgent;
use App\Models\RagAgent;
use App\Models\RagMessage;
use App\Services\RagSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
            ->get(['role', 'content', 'sources']);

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
        
        // Fetch prior history from DB to pass to the agent
        $priorHistory = RagMessage::where('rag_agent_id', $agent->id)
            ->orderBy('id', 'asc')
            ->get();

        return response()->stream(function () use ($agent, $userMessage, $priorHistory) {
            // Prevent PHP 30-second execution timeout during long LLM generations
            set_time_limit(0);

            // Disable output buffering
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            // Save user message to DB
            RagMessage::create([
                'rag_agent_id' => $agent->id,
                'role'         => 'user',
                'content'      => $userMessage,
            ]);

            // ── 1. Semantic retrieval ────────────────────────────────────────
            $this->sse('status', 'Retrieving relevant document chunks...');

            try {
                $chunks = $this->searchService->search($userMessage, $agent->id);
            } catch (\Throwable $e) {
                $this->sse('error', 'Embedding failed: ' . $e->getMessage());
                $this->sse('done', '');
                return;
            }

            $hasDocuments = $agent->documents()->exists();
            $sources = [];
            
            if (empty($chunks)) {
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
                return;
            }

            // ── 2. Build context for agent ───────────────────────────────────
            $context = $this->searchService->buildContext($chunks);

            // ── 3. Stream LLM response ───────────────────────────────────────
            $model    = $agent->model ?: config('ai.default_model', 'minicpm-v4.6');
            $ragAgent = new DocumentRagAgent($context, $priorHistory);

            $this->sse('status', 'Generating answer...');

            $fullAssistantText = '';

            try {
                $streamResponse = $ragAgent->stream(
                    prompt:   $userMessage,
                    provider: 'ollama',
                    model:    $model,
                    timeout:  120,
                );

                foreach ($streamResponse as $event) {
                    if ($event instanceof \Laravel\Ai\Streaming\Events\TextDelta) {
                        $text = $event->delta ?? '';
                        if ($text !== '') {
                            $fullAssistantText .= $text;
                            $this->sse('chunk', $text);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->sse('error', 'Generation failed: ' . $e->getMessage());
                $this->sse('done', '');
                return;
            }

            // ── 4. Send sources so client can render badges ──────────────────
            $sources = array_values(array_map(fn ($chunk, $i) => [
                'source_num'    => $i + 1,
                'id'            => $chunk['id'],
                'document_name' => $chunk['document_name'],
                'document_id'   => $chunk['document_id'],
                'chunk_index'   => $chunk['chunk_index'],
                'similarity'    => $chunk['similarity'],
                'content'       => $chunk['content'],
            ], $chunks, array_keys($chunks)));

            $this->sseFull('sources', json_encode(['sources' => $sources]));
            $this->sse('done', '');

            // Save generated assistant message to DB
            RagMessage::create([
                'rag_agent_id' => $agent->id,
                'role'         => 'assistant',
                'content'      => $fullAssistantText,
                'sources'      => $sources,
            ]);

        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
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

    // ─── Auth ─────────────────────────────────────────────────────────────────

    private function ensureOwns(Request $request, RagAgent $agent): void
    {
        if ($agent->user_id !== $request->user()->id) {
            abort(403, 'Forbidden.');
        }
    }
}
