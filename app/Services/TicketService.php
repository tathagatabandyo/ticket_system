<?php

namespace App\Services;

use App\Enums\TicketStatus;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class TicketService
{
    /**
     * @param  array{title: string, description: string}  $data
     */
    public function createTicket(User $user, array $data): Ticket
    {
        $ticket = $user->tickets()->create([
            'title' => $data['title'],
            'description' => $data['description'],
            'status' => TicketStatus::Open,
        ]);

        return $ticket->load('user.role')->loadCount('replies');
    }

    /**
     * @param  array{search?: string|null, status?: string|null, per_page?: int|null}  $filters
     */
    public function getTickets(User $user, array $filters): LengthAwarePaginator
    {
        $query = Ticket::query()
            ->with('user.role')
            ->withCount('replies')
            ->searchTitle($filters['search'] ?? null)
            ->status($filters['status'] ?? null)
            ->latest();

        if (! $this->canViewAllTickets($user)) {
            $query->where('user_id', $user->id);
        }

        return $query->paginate($filters['per_page'] ?? 10);
    }

    /**
     * @throws AuthorizationException
     */
    public function getTicketById(User $user, Ticket $ticket): Ticket
    {
        $this->ensureCanAccess($user, $ticket);

        return $ticket->load('user.role')->loadCount('replies');
    }

    /**
     * @throws AuthorizationException
     */
    public function updateStatus(User $user, Ticket $ticket, string $status): Ticket
    {
        $this->ensureCanAccess($user, $ticket);

        $ticket->update([
            'status' => $status,
        ]);

        return $ticket->load('user.role')->loadCount('replies');
    }

    /**
     * @throws AuthorizationException
     */
    public function ensureCanAccess(User $user, Ticket $ticket): void
    {
        if ($this->canViewAllTickets($user) || $ticket->user_id === $user->id) {
            return;
        }

        throw new AuthorizationException('You are not allowed to access this ticket.');
    }

    private function canViewAllTickets(User $user): bool
    {
        $user->loadMissing('role');

        return in_array($user->role?->slug, ['admin', 'support'], true);
    }
}
