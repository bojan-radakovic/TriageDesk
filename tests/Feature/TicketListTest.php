<?php

use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Tests\TestCase;

/** @return list<int> */
function idsOf(User $agent, string $query = ''): array
{
    /** @var list<int> */
    return agent($agent, 'GET', "tickets?$query")->assertOk()->json('data.*.id');
}

test('the list has the tickets of the team, the newest first', function (): void {
    $team = Team::factory()->create();
    [$old, $new] = Ticket::factory(2)->for($team)->create();
    Ticket::factory()->create();

    expect(idsOf(User::factory()->for($team)->create()))->toBe([$new->id, $old->id]);
});

test('the list can be filtered', function (string $field, string $wanted, string $other): void {
    $agent = User::factory()->create();
    $colleague = User::factory()->for($agent->team)->create();
    [$wanted, $other] = str_replace(['me', 'colleague'], [(string) $agent->id, (string) $colleague->id], [$wanted, $other]);
    $ticket = Ticket::factory()->for($agent->team)->create([$field => $wanted]);
    Ticket::factory()->for($agent->team)->create([$field => $other]);
    Ticket::factory()->create([$field => $wanted]);

    expect(idsOf($agent, "$field=$wanted"))->toBe([$ticket->id]);
})->with([
    ['status', 'open', 'waiting'], ['priority', 'P1', 'P2'], ['category', 'billing', 'other'], ['assigned_to', 'me', 'colleague'],
]);

test('all filters must match', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create(['status' => 'open', 'priority' => 'P1']);
    Ticket::factory()->for($agent->team)->create(['status' => 'open', 'priority' => 'P2']);

    expect(idsOf($agent, 'status=open&priority=P1'))->toBe([$ticket->id]);
});

test('the list has pages, and their links keep the filters', function (): void {
    $agent = User::factory()->create();
    Ticket::factory(26)->for($agent->team)->create(['status' => 'open']);

    expect(idsOf($agent))->toHaveCount(25)->and(idsOf($agent, 'page=2'))->toHaveCount(1);
    $page = agent($agent, 'GET', 'tickets?status=open&per_page=10')->assertJsonCount(10, 'data')->assertJsonPath('meta.total', 26);
    expect($page->json('links.next'))->toContain('status=open')->toContain('per_page=10');
});

test('a filter with a wrong value is refused', function (string $query): void {
    agent(User::factory()->create(), 'GET', "tickets?$query")->assertUnprocessable();
})->with(['status=closed', 'priority=P5', 'assigned_to=me', 'per_page=0', 'per_page=101', 'category[]=billing', 'search[]=a']);

test('the list, the changes and the usage need a token for the API', function (string $method, string $path): void {
    /** @var TestCase $this */
    $ticket = Ticket::factory()->create();
    $path = '/api/'.str_replace('ID', (string) $ticket->id, $path);
    $agent = User::factory()->for($ticket->team)->create();

    $this->json($method, $path)->assertUnauthorized();
    $this->withToken(tokenOf($agent, ['mcp']))->json($method, $path)->assertForbidden();
})->with([['GET', 'tickets'], ['PATCH', 'tickets/ID'], ['POST', 'tickets/ID/reply'], ['GET', 'usage'], ['POST', 'broadcasting/auth']]);
