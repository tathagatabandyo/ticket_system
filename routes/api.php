<?php

use App\Http\Controllers\AuthController;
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

    Route::prefix('tickets')->group(function () {
        Route::post('/', [TicketController::class, 'createTickets']);
        Route::get('/', [TicketController::class, 'getTickets']);
        Route::get('/{ticket}', [TicketController::class, 'getTicketById']);
        Route::get('/{ticket}/replies', [TicketController::class, 'getTicketReplies']);
        Route::post('/{ticket}/reply', [TicketController::class, 'ticketReply']);
        Route::patch('/{ticket}/status', [TicketController::class, 'updateTicketStatus']);
    });
});
