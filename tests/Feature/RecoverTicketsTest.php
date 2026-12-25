<?php

use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Jobs\TriageTicket;
use App\Models\Ticket;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeSecond;

beforeEach(function (): void {
    Queue::fake();
    freezeSecond();
});

test('a ticket that is still new after two minutes is sent to the triage again', function (int $seconds, int $jobs): void {
    $ticket = Ticket::factory()->create(['created_at' => now()->subSeconds($seconds)]);

    expect(Artisan::call('triage:recover'))->toBe(0);

    Queue::assertPushedTimes(TriageTicket::class, $jobs);
    expect($ticket->refresh()->status)->toBe(TicketStatus::New);
})->with([[119, 0], [120, 1], [3599, 1]]);

test('a ticket that is still new after an hour goes to a human', function (): void {
    $ticket = Ticket::factory()->create(['created_at' => now()->subHour()]);

    expect(Artisan::call('triage:recover'))->toBe(0);

    Queue::assertNotPushed(TriageTicket::class);
    expect($ticket->refresh()->only('status', 'needs_human_reason'))->toBe([
        'status' => TicketStatus::NeedsHuman, 'needs_human_reason' => NeedsHumanReason::NotTriaged,
    ]);
});

test('other tickets are left alone', function (TicketStatus $status): void {
    $ticket = Ticket::factory()->create(['status' => $status, 'created_at' => now()->subDay()]);
    $recent = Ticket::factory()->create(['status' => $status, 'created_at' => now()->subMinutes(5)]);

    expect(Artisan::call('triage:recover'))->toBe(0);

    Queue::assertNotPushed(TriageTicket::class);
    expect([$ticket->refresh()->status, $recent->refresh()->status])->toBe([$status, $status]);
})->with([TicketStatus::Triaged, TicketStatus::NeedsHuman, TicketStatus::Open, TicketStatus::Waiting, TicketStatus::Resolved]);

test('it runs every minute', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'triage:recover'));

    expect($event->expression)->toBe('* * * * *');
});
