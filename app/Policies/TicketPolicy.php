<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class TicketPolicy
{
    public function view(User $user, Ticket $ticket): Response
    {
        return $this->update($user, $ticket);
    }

    public function update(User $user, Ticket $ticket): Response
    {
        return $user->team_id === $ticket->team_id ? Response::allow() : Response::denyAsNotFound();
    }
}
