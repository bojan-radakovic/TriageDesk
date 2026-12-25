<?php

namespace App\Console\Commands;

use App\Enums\TicketStatus;
use App\Events\SlaBreached;
use App\Models\Ticket;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('sla:check')]
#[Description('Mark tickets that waited too long for a first reply')]
class CheckSla extends Command
{
    public function handle(): int
    {
        $this->late()->lazyById()->each(function (Ticket $ticket): void {
            // Checked again while marking, so a reply in the meantime counts, and two runs announce a ticket once.
            if ($this->late()->whereKey($ticket->id)->update(['sla_breached_at' => now()]) === 1) {
                SlaBreached::announce($ticket);
            }
        });

        return self::SUCCESS;
    }

    /** @return Builder<Ticket> */
    private function late(): Builder
    {
        return Ticket::query()
            ->whereNull('sla_breached_at')
            ->whereNull('first_replied_at')
            ->where('status', '!=', TicketStatus::Resolved)
            ->where('sla_due_at', '<=', now());
    }
}
