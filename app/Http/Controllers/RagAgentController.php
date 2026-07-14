<?php

namespace App\Http\Controllers;

use App\Models\RagAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RagAgentController extends Controller
{
    /**
     * List the authenticated user's agents.
     */
    public function index(Request $request): JsonResponse
    {
        $agents = $request->user()
            ->ragAgents()
            ->withCount(['documents', 'chunks'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (RagAgent $agent) => [
                'id'             => $agent->id,
                'name'           => $agent->name,
                'description'    => $agent->description,
                'model'          => $agent->model,
                'document_count' => $agent->documents_count,
                'chunk_count'    => $agent->chunks_count,
                'created_at'     => $agent->created_at->toISOString(),
            ]);

        return $this->success('Agents retrieved.', ['agents' => $agents]);
    }

    /**
     * Create a new agent.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'model'       => ['nullable', 'string', Rule::in($this->availableModelValues())],
        ]);

        $agent = $request->user()->ragAgents()->create([
            'name'        => $validated['name'],
            'description' => $validated['description'] ?? null,
            'model'       => $validated['model'] ?? config('ai.default_model', 'minicpm-v4.6'),
        ]);

        return $this->success('Agent created.', [
            'agent' => [
                'id'          => $agent->id,
                'name'        => $agent->name,
                'description' => $agent->description,
                'model'       => $agent->model,
                'created_at'  => $agent->created_at->toISOString(),
            ],
        ], 201);
    }

    /**
     * Update an agent's settings (currently: model).
     */
    public function update(Request $request, RagAgent $agent): JsonResponse
    {
        $this->ensureOwns($request, $agent);

        $validated = $request->validate([
            'model' => ['required', 'string', Rule::in($this->availableModelValues())],
        ]);

        $agent->update(['model' => $validated['model']]);

        return $this->success('Agent updated.', [
            'agent' => [
                'id'          => $agent->id,
                'name'        => $agent->name,
                'description' => $agent->description,
                'model'       => $agent->model,
                'created_at'  => $agent->created_at->toISOString(),
            ],
        ]);
    }

    /**
     * Delete an agent and all its documents/chunks.
     */
    public function destroy(Request $request, RagAgent $agent): JsonResponse
    {
        $this->ensureOwns($request, $agent);

        $agent->delete();

        return $this->success('Agent deleted.');
    }

    /**
     * List the models selectable for chat, so the frontend doesn't hardcode
     * a second copy of the list that could drift from server-side validation.
     */
    public function models(): JsonResponse
    {
        return $this->success('Models retrieved.', [
            'models' => config('ai.available_models', []),
        ]);
    }

    /**
     * Ensure the agent belongs to the authenticated user.
     */
    private function ensureOwns(Request $request, RagAgent $agent): void
    {
        if ($agent->user_id !== $request->user()->id) {
            abort(404, 'Not found.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function availableModelValues(): array
    {
        return array_column(config('ai.available_models', []), 'value');
    }
}
