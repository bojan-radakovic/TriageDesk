<?php

use App\Enums\TicketStatus;
use App\Events\TicketAssigned;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\freezeSecond;

beforeEach(function (): void {
    freezeSecond();
    Event::fake([TicketAssigned::class]);
});

test('an agent can change status, priority and agent', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create(['status' => 'triaged', 'priority' => 'P3']);

    agent($agent, 'PATCH', "tickets/{$ticket->id}", ['status' => 'open', 'priority' => 'P1', 'assigned_to' => $agent->id])
        ->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.priority', 'P1')->assertJsonPath('data.assigned_to', $agent->id);

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Open)
        ->and($ticket->assigned_to)->toBe($agent->id)
        ->and($ticket->sla_due_at->equalTo($ticket->created_at->addHour()))->toBeTrue();
    Event::assertDispatchedTimes(TicketAssigned::class, 1);
});

test('only what is sent changes', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create(['status' => 'open', 'priority' => 'P3', 'assigned_to' => $agent->id, 'sla_due_at' => '2026-05-05']);

    agent($agent, 'PATCH', "tickets/{$ticket->id}", ['status' => 'resolved', 'priority' => 'P3'])->assertOk();

    expect($ticket->refresh()->only('assigned_to', 'sla_due_at'))->toEqual(['assigned_to' => $agent->id, 'sla_due_at' => now()->parse('2026-05-05')]);
    Event::assertNotDispatched(TicketAssigned::class);
});

test('a ticket can be given back', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create(['assigned_to' => $agent->id]);

    agent($agent, 'PATCH', "tickets/{$ticket->id}", ['assigned_to' => null])->assertOk();

    expect($ticket->refresh()->assigned_to)->toBeNull();
    Event::assertDispatchedTimes(TicketAssigned::class, 1);
});

test('an agent of another team cannot get the ticket', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create();

    agent($agent, 'PATCH', "tickets/{$ticket->id}", ['assigned_to' => User::factory()->create()->id])->assertUnprocessable();

    expect($ticket->refresh()->assigned_to)->toBeNull();
});

/** @param array<string, mixed> $changes */
function refused(array $changes): void
{
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create();

    agent($agent, 'PATCH', "tickets/{$ticket->id}", $changes)->assertUnprocessable();
}

test('a wrong change is refused', function (array $changes): void {
    /** @var array<string, mixed> $changes */
    refused($changes);
})->with([
    'nothing' => [[]],
    'only another field' => [['subject' => 'x']],
    'status of the server' => [['status' => 'new']],
    'another status of the server' => [['status' => 'triaged']],
    'no status' => [['status' => null]],
    'no priority' => [['priority' => null]],
    'unknown priority' => [['priority' => 'P5']],
]);

test('a ticket of another team cannot be changed', function (): void {
    $ticket = Ticket::factory()->create(['status' => 'triaged']);

    agent(User::factory()->create(), 'PATCH', "tickets/{$ticket->id}", ['status' => 'resolved'])->assertNotFound();

    expect($ticket->refresh()->status)->toBe(TicketStatus::Triaged);
});
