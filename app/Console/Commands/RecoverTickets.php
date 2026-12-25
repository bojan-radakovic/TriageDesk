<?php

namespace App\Console\Commands;

use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Jobs\TriageTicket;
use App\Models\Ticket;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('triage:recover')]
#[Description('Send tickets that are still new to the triage again, and old ones to a human')]
class RecoverTickets extends Command
{
    public function handle(): int
    {
        Ticket::query()
            ->where('status', TicketStatus::New)
            ->where('created_at', '<=', now()->subHour())
            ->lazyById()
            ->each(fn (Ticket $ticket) => $ticket->finishTriage([
                'status' => TicketStatus::NeedsHuman, 'needs_human_reason' => NeedsHumanReason::NotTriaged,
            ]));

        // A ticket whose job is still waiting is skipped, because the job is unique.
        Ticket::query()
            ->where('status', TicketStatus::New)
            ->where('created_at', '<=', now()->subSeconds(config()->integer('triage.recover_after')))
            ->lazyById()
            ->each(function (Ticket $ticket): void {
                TriageTicket::dispatch($ticket);
            });

        return self::SUCCESS;
    }
}
