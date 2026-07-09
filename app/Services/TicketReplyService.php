<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class TicketReplyService
{
    public function __construct(private readonly TicketService $ticketService) {}

    /**
     * @param  array{per_page?: int|null}  $filters
     *
     * @throws AuthorizationException
     */
    public function getReplies(User $user, Ticket $ticket, array $filters): LengthAwarePaginator
    {
        $this->ticketService->ensureCanAccess($user, $ticket);

        return $ticket->replies()
            ->with('user.role')
            ->latest()
            ->paginate($filters['per_page'] ?? 10);
    }

    /**
     * @param  array{message: string}  $data
     *
     * @throws AuthorizationException
     */
    public function createReply(User $user, Ticket $ticket, array $data): TicketReply
    {
        $this->ticketService->ensureCanAccess($user, $ticket);

        $reply = $ticket->replies()->create([
            'user_id' => $user->id,
            'message' => $data['message'],
        ]);

        return $reply->load('user.role');
    }
}
