<?php

use App\Events\SlaBreached;
use App\Models\Team;
use App\Models\Ticket;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\travel;

beforeEach(function (): void {
    freezeSecond();
    Event::fake([SlaBreached::class]);
});

test('a new ticket must be answered in four hours', function (): void {
    Queue::fake();
    deliver(Team::factory()->create())->assertAccepted();

    expect(Ticket::query()->sole()->sla_due_at->equalTo(now()->addHours(4)))->toBeTrue();
});

test('the triage sets the time, counted from the arrival', function (string $priority, int $hours): void {
    fakeAi(answer(['priority' => $priority]));
    $ticket = Ticket::factory()->create();
    travel(10)->minutes();

    expect(triage($ticket)->sla_due_at->equalTo($ticket->created_at->addHours($hours)))->toBeTrue();
})->with([['P1', 1], ['P2', 4], ['P3', 24], ['P4', 72]]);

test('a priority of an agent stays after the triage', function (): void {
    fakeAi(answer(['priority' => 'P4']));
    $ticket = triage(Ticket::factory()->create(['priority' => 'P1']));

    expect($ticket->priority?->value)->toBe('P1')
        ->and($ticket->category)->toBe('billing')
        ->and($ticket->sla_due_at->equalTo($ticket->created_at->addHour()))->toBeTrue();
});

test('a late ticket is announced once', function (): void {
    $ticket = Ticket::factory()->create(['sla_due_at' => now()->addMinute()]);

    Artisan::call('sla:check');
    expect($ticket->refresh()->sla_breached_at)->toBeNull();

    travel(1)->minutes();
    Artisan::call('sla:check');
    $at = $ticket->refresh()->sla_breached_at;
    travel(1)->minutes();
    Artisan::call('sla:check');

    expect($at)->not->toBeNull()->and($ticket->refresh()->sla_breached_at)->toEqual($at);
    Event::assertDispatchedTimes(SlaBreached::class, 1);
});

/** @param array<string, mixed> $changes */
function late(array $changes = []): Ticket
{
    return Ticket::factory()->create(['sla_due_at' => now()->subMinute(), ...$changes]);
}

test('a ticket with a reply or a solution is not late', function (array $changes): void {
    /** @var array<string, mixed> $changes */
    late($changes);

    Artisan::call('sla:check');

    Event::assertNotDispatched(SlaBreached::class);
})->with(['reply' => [['first_replied_at' => '2026-05-05']], 'resolved' => [['status' => 'resolved']]]);

test('what happens while the command runs counts', function (array $meanwhile): void {
    $ticket = late();
    $other = late();
    // The command has read the ticket, but not marked it yet.
    Ticket::retrieved(function (Ticket $read) use ($ticket, $meanwhile): void {
        if ($read->id === $ticket->id) {
            /** @var array<string, mixed> $meanwhile */
            DB::table('tickets')->where('id', $ticket->id)->update($meanwhile);
        }
    });

    Artisan::call('sla:check');

    Event::assertDispatchedTimes(SlaBreached::class, 1);
    Event::assertDispatched(SlaBreached::class, fn (SlaBreached $event): bool => $event->broadcastWith()['id'] === $other->id);
})->with(['another run' => [['sla_breached_at' => '2026-05-05']], 'a reply' => [['first_replied_at' => '2026-05-05']]]);
