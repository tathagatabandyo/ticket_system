<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\RagAgentController;
use App\Http\Controllers\RagChatController;
use App\Http\Controllers\RagDocumentController;
use App\Http\Controllers\TicketController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);

Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    // ── Tickets ──────────────────────────────────────────────────────────────
    Route::prefix('tickets')->group(function () {
        Route::post('/', [TicketController::class, 'createTickets']);
        Route::get('/', [TicketController::class, 'getTickets']);
        Route::get('/{ticket}', [TicketController::class, 'getTicketById']);
        Route::get('/{ticket}/replies', [TicketController::class, 'getTicketReplies']);
        Route::post('/{ticket}/reply', [TicketController::class, 'ticketReply']);
        Route::patch('/{ticket}/status', [TicketController::class, 'updateTicketStatus']);
    });

    // ── RAG Studio ───────────────────────────────────────────────────────────
    Route::prefix('rag')->group(function () {
        // Agents
        Route::get('/agents', [RagAgentController::class, 'index']);
        Route::post('/agents', [RagAgentController::class, 'store']);
        Route::patch('/agents/{agent}', [RagAgentController::class, 'update']);
        Route::delete('/agents/{agent}', [RagAgentController::class, 'destroy']);
        Route::get('/models', [RagAgentController::class, 'models']);

        // Documents (scoped under agent)
        Route::get('/agents/{agent}/documents', [RagDocumentController::class, 'index']);
        Route::post('/agents/{agent}/documents', [RagDocumentController::class, 'store'])->middleware('throttle:rag-upload');
        Route::get('/agents/{agent}/documents/{document}/status', [RagDocumentController::class, 'status']);
        Route::delete('/agents/{agent}/documents/{document}', [RagDocumentController::class, 'destroy']);

        // Chat (SSE streaming)
        Route::get('/agents/{agent}/chat', [RagChatController::class, 'history']);
        Route::post('/agents/{agent}/chat', [RagChatController::class, 'stream'])->middleware('throttle:rag-chat');
        Route::delete('/agents/{agent}/chat', [RagChatController::class, 'clear']);
    });
});
