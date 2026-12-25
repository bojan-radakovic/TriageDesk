<?php

namespace App\Http\Controllers;

use App\Http\Resources\TicketResource;
use App\Models\Ticket;

class TicketController
{
    public function show(Ticket $ticket): TicketResource
    {
        return new TicketResource($ticket);
    }
}
