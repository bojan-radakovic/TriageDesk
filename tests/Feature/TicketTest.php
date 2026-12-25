<?php

use App\Models\Ticket;
use App\Models\User;

use function Pest\Laravel\get;
use function Pest\Laravel\withToken;

test('an agent can read a ticket of the team', function (): void {
    $ticket = Ticket::factory()->create([
        'status' => 'needs_human', 'category' => 'billing', 'priority' => 'P2', 'language' => 'en', 'summary' => 'Charged twice.',
        'suggested_reply' => 'Hello', 'triage_confidence' => 0.6, 'needs_human_reason' => 'low_confidence',
    ]);
    $agent = User::factory()->for($ticket->team)->create();
    $reply = $ticket->replies()->create(['user_id' => $agent->id, 'idempotency_key' => 'r1', 'body' => 'Hello Ana']);
    $note = $ticket->notes()->create(['user_id' => $agent->id, 'source' => 'mcp', 'body' => 'Call back']);

    withToken(tokenOf($agent))->get("/api/tickets/{$ticket->id}")->assertOk()->assertExactJson(['data' => [
        'id' => $ticket->id,
        'status' => 'needs_human',
        'channel' => 'email',
        'subject' => $ticket->subject,
        'body' => $ticket->body,
        'customer_email' => $ticket->customer_email,
        'category' => 'billing',
        'priority' => 'P2',
        'language' => 'en',
        'summary' => 'Charged twice.',
        'suggested_reply' => 'Hello',
        'triage_confidence' => 0.6,
        'needs_human_reason' => 'low_confidence',
        'assigned_to' => null,
        'sla_due_at' => $ticket->sla_due_at->toJSON(),
        'sla_breached_at' => null,
        'first_replied_at' => null,
        'created_at' => $ticket->created_at->toJSON(),
        'notes' => [['id' => $note->id, 'user_id' => $agent->id, 'source' => 'mcp', 'body' => 'Call back', 'created_at' => $note->created_at->toJSON()]],
        'replies' => [['id' => $reply->id, 'user_id' => $agent->id, 'body' => 'Hello Ana', 'created_at' => $reply->created_at->toJSON()]],
    ]]);
});

test('a ticket of another team answers like one that does not exist', function (): void {
    $ticket = Ticket::factory()->create();
    $token = tokenOf(User::factory()->create());

    $foreign = withToken($token)->get("/api/tickets/{$ticket->id}")->assertNotFound();
    $missing = withToken($token)->get('/api/tickets/'.($ticket->id + 1))->assertNotFound();

    expect($foreign->getContent())->toBe($missing->getContent());
});

test('a token is needed, also to learn that a ticket does not exist', function (): void {
    $ticket = Ticket::factory()->create();

    get("/api/tickets/{$ticket->id}")->assertUnauthorized();
    get('/api/tickets/999999')->assertUnauthorized();
    withToken('1|wrong')->get("/api/tickets/{$ticket->id}")->assertUnauthorized();
});

test('an expired token is refused', function (): void {
    $ticket = Ticket::factory()->create();
    $agent = User::factory()->for($ticket->team)->create();

    withToken(tokenOf($agent, expires: now()->subSecond()))->get("/api/tickets/{$ticket->id}")->assertUnauthorized();
});

test('a token for something else is refused', function (): void {
    $ticket = Ticket::factory()->create();
    $agent = User::factory()->for($ticket->team)->create();

    withToken(tokenOf($agent, ['mcp']))->get("/api/tickets/{$ticket->id}")->assertForbidden();
});
