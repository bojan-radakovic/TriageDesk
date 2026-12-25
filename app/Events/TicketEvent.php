<?php

namespace App\Events;

use App\Models\Ticket;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Throwable;

/** Tells the agents of a team that a ticket has changed. It never contains text of the customer. */
abstract class TicketEvent implements ShouldBroadcast
{
    public string $queue = 'background';

    /** @var array<string, mixed> */
    private readonly array $data;

    private readonly int $teamId;

    final public function __construct(Ticket $ticket)
    {
        $ticket = $ticket->refresh();
        $this->teamId = $ticket->team_id;
        $this->data = $ticket->only(['id', 'status', 'needs_human_reason', 'category', 'priority', 'assigned_to', 'sla_due_at', 'sla_breached_at']);
    }

    /** For after the change was stored. The change counts, so a queue that is down must not turn it into an error. */
    public static function announce(Ticket $ticket): void
    {
        try {
            event(new static($ticket));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("teams.{$this->teamId}");
    }

    public function broadcastAs(): string
    {
        return class_basename($this);
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->data;
    }
}
