<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateTicketReplyRequest;
use App\Http\Requests\CreateTicketRequest;
use App\Http\Requests\ListTicketRepliesRequest;
use App\Http\Requests\ListTicketsRequest;
use App\Http\Requests\UpdateTicketStatusRequest;
use App\Http\Resources\TicketReplyResource;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Services\TicketReplyService;
use App\Services\TicketService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function __construct(
        private readonly TicketService $ticketService,
        private readonly TicketReplyService $ticketReplyService,
    ) {}

    public function createTickets(CreateTicketRequest $request): JsonResponse
    {
        $ticket = $this->ticketService->createTicket($request->user(), $request->validated());

        return $this->success('Ticket created successfully.', [
            'ticket' => new TicketResource($ticket),
        ], 201);
    }

    public function getTickets(ListTicketsRequest $request): JsonResponse
    {
        $tickets = $this->ticketService->getTickets($request->user(), [
            'search' => $request->string('search')->toString(),
            'status' => $request->string('status')->toString(),
            'per_page' => $request->integer('per_page', 15),
        ]);

        return $this->success('Tickets fetched successfully.', [
            'tickets' => TicketResource::collection($tickets->items()),
            'pagination' => $this->paginationMeta($tickets),
        ]);
    }

    public function getTicketById(Request $request, Ticket $ticket): JsonResponse
    {
        try {
            $ticket = $this->ticketService->getTicketById($request->user(), $ticket);
        } catch (AuthorizationException $exception) {
            return $this->error($exception->getMessage(), (object) [], 403);
        }

        return $this->success('Ticket fetched successfully.', [
            'ticket' => new TicketResource($ticket),
        ]);
    }

    public function getTicketReplies(ListTicketRepliesRequest $request, Ticket $ticket): JsonResponse
    {
        try {
            $replies = $this->ticketReplyService->getReplies($request->user(), $ticket, [
                'per_page' => $request->integer('per_page', 10),
            ]);
        } catch (AuthorizationException $exception) {
            return $this->error($exception->getMessage(), (object) [], 403);
        }

        return $this->success('Ticket replies fetched successfully.', [
            'replies' => TicketReplyResource::collection($replies->items()),
            'pagination' => $this->paginationMeta($replies),
        ]);
    }

    public function ticketReply(CreateTicketReplyRequest $request, Ticket $ticket): JsonResponse
    {
        try {
            $reply = $this->ticketReplyService->createReply($request->user(), $ticket, $request->validated());
        } catch (AuthorizationException $exception) {
            return $this->error($exception->getMessage(), (object) [], 403);
        }

        return $this->success('Ticket reply created successfully.', [
            'reply' => new TicketReplyResource($reply),
        ], 201);
    }

    public function updateTicketStatus(UpdateTicketStatusRequest $request, Ticket $ticket): JsonResponse
    {
        try {
            $ticket = $this->ticketService->updateStatus(
                $request->user(),
                $ticket,
                $request->validated('status'),
            );
        } catch (AuthorizationException $exception) {
            return $this->error($exception->getMessage(), (object) [], 403);
        }

        return $this->success('Ticket status updated successfully.', [
            'ticket' => new TicketResource($ticket),
        ]);
    }

    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
