<?php

use App\Events\SlaBreached;
use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Events\TicketTriaged;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeSecond;

test('an event goes to the channel of the team, without text of the customer', function (string $class, string $name): void {
    freezeSecond();
    /** @var class-string<TicketCreated|TicketTriaged|TicketAssigned|SlaBreached> $class */
    $ticket = Ticket::factory()->create(['status' => 'needs_human', 'priority' => 'P1', 'category' => 'billing', 'needs_human_reason' => 'low_confidence']);
    $event = new $class($ticket);

    expect($event->broadcastOn()->name)->toBe("private-teams.{$ticket->team_id}")
        ->and($event->broadcastAs())->toBe($name)
        ->and(json_decode((string) json_encode($event->broadcastWith()), true))->toBe([
            'id' => $ticket->id, 'status' => 'needs_human', 'needs_human_reason' => 'low_confidence', 'category' => 'billing', 'priority' => 'P1',
            'assigned_to' => null, 'sla_due_at' => $ticket->sla_due_at->toJSON(), 'sla_breached_at' => null,
        ]);
})->with([
    [TicketCreated::class, 'TicketCreated'], [TicketTriaged::class, 'TicketTriaged'],
    [TicketAssigned::class, 'TicketAssigned'], [SlaBreached::class, 'SlaBreached'],
]);

test('a message is announced once, also when it is delivered twice', function (): void {
    Queue::fake();
    Event::fake([TicketCreated::class]);
    $team = Team::factory()->create();

    deliver($team)->assertAccepted();
    deliver($team)->assertAccepted();

    Event::assertDispatchedTimes(TicketCreated::class, 1);
});

test('the end of the triage is announced', function (float $confidence, string $status): void {
    Event::fake([TicketTriaged::class]);
    fakeAi(answer(['confidence' => $confidence]));

    triage(Ticket::factory()->create());

    Event::assertDispatchedTimes(TicketTriaged::class, 1);
    Event::assertDispatched(TicketTriaged::class, fn (TicketTriaged $event): bool => json_encode($event->broadcastWith()['status']) === "\"$status\"");
})->with([[0.9, 'triaged'], [0.1, 'needs_human']]);

test('a ticket that was given up is announced', function (): void {
    Event::fake([TicketTriaged::class]);
    Ticket::factory()->create(['created_at' => now()->subHours(2)]);

    Artisan::call('triage:recover');

    Event::assertDispatchedTimes(TicketTriaged::class, 1);
});

test('a result that comes too late is not announced', function (): void {
    Event::fake([TicketTriaged::class]);
    $ticket = Ticket::factory()->create(['status' => 'open']);

    $ticket->finishTriage(['status' => 'triaged']);

    expect($ticket->refresh()->status->value)->toBe('open');
    Event::assertNotDispatched(TicketTriaged::class);
});

test('events do not wait behind the triage', function (): void {
    Queue::fake();

    TicketTriaged::announce(Ticket::factory()->create());

    Queue::assertPushedOn('background', BroadcastEvent::class);
});

test('only agents of the team can listen', function (): void {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'key', 'broadcasting.connections.reverb.secret' => 'secret', 'broadcasting.connections.reverb.app_id' => 'id']);
    require base_path('routes/channels.php');
    $agent = User::factory()->create();
    $listen = fn (string $team) => agent($agent, 'POST', 'broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-teams.$team"]);

    $listen((string) $agent->team_id)->assertOk()->assertJsonStructure(['auth']);
    $listen((string) Team::factory()->create()->id)->assertForbidden();
    $listen("{$agent->team_id}x")->assertForbidden();
});
