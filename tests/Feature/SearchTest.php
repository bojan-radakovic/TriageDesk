<?php

use App\Enums\McpOutcome;
use App\Models\McpCall;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Jobs\MakeSearchable;
use Meilisearch\Client;
use Meilisearch\Contracts\TasksQuery;

// These tests use a real Meilisearch, with an index of their own.
beforeEach(function (): void {
    config(['scout.driver' => 'meilisearch', 'scout.prefix' => Str::random(12).'_']);
    Artisan::call('scout:sync-index-settings');
});

afterEach(function (): void {
    app(Client::class)->deleteIndex((new Ticket)->searchableAs());
});

/** Meilisearch works in the background, so this waits for it. */
function indexed(): void
{
    $client = app(Client::class);
    $query = (new TasksQuery)->setIndexUids([(new Ticket)->searchableAs()])->setStatuses(['enqueued', 'processing']);
    for ($i = 0; $i < 200 && count($client->getTasks($query)->getResults()) > 0; $i++) {
        usleep(50_000);
    }
}

/** @return list<int> */
function found(User $agent, string $search, string $more = ''): array
{
    indexed();

    /** @var list<int> */
    return agent($agent, 'GET', 'tickets?search='.urlencode($search).$more)->assertOk()->json('data.*.id');
}

test('a word is found in the subject, the body and the summary, the best match first', function (): void {
    $agent = User::factory()->create();
    $text = ['subject' => 'a', 'body' => 'b', 'summary' => 'c'];
    $body = Ticket::factory()->for($agent->team)->create([...$text, 'body' => 'zebra']);
    $subject = Ticket::factory()->for($agent->team)->create([...$text, 'subject' => 'zebra']);
    $summary = Ticket::factory()->for($agent->team)->create([...$text, 'summary' => 'zebra']);
    Ticket::factory()->for($agent->team)->create($text);

    expect(found($agent, 'zebra'))->toBe([$subject->id, $summary->id, $body->id])
        ->and(found($agent, 'giraffe'))->toBe([]);
});

test('the summary can be found after the triage', function (): void {
    fakeAi(answer(['summary' => 'About a zebra.']));
    $ticket = triage(Ticket::factory()->create());

    expect(found(User::factory()->for($ticket->team)->create(), 'zebra'))->toBe([$ticket->id]);
});

test('the search works together with the filters', function (): void {
    $agent = User::factory()->create();
    $open = Ticket::factory()->for($agent->team)->create(['subject' => 'zebra', 'status' => 'open']);
    Ticket::factory()->for($agent->team)->create(['subject' => 'zebra', 'status' => 'waiting']);

    expect(found($agent, 'zebra', '&status=open'))->toBe([$open->id]);
});

test('tickets of other teams do not take the places of the own ones', function (): void {
    $agent = User::factory()->create();
    Ticket::factory(201)->for(User::factory()->create()->team)->create(['subject' => 'zebra', 'body' => 'zebra', 'summary' => 'zebra']);
    $own = Ticket::factory()->for($agent->team)->create(['subject' => 'a', 'body' => 'one zebra', 'summary' => 'c']);

    expect(found($agent, 'zebra'))->toBe([$own->id]);
});

test('a wrong index shows nothing of another team', function (): void {
    $agent = User::factory()->create();
    $foreign = Ticket::factory()->create();
    app(Client::class)->index($foreign->searchableAs())->addDocuments([['id' => $foreign->id, 'team_id' => $agent->team_id, 'subject' => 'zebra']], 'id');

    expect(found($agent, 'zebra'))->toBe([]);
});

test('a search that is down answers 503, and nothing else breaks', function (): void {
    $host = config('scout.meilisearch.host');
    config(['scout.meilisearch.host' => 'http://127.0.0.1:1']);
    app()->forgetInstance(Client::class);
    app()->forgetInstance(EngineManager::class);
    $agent = User::factory()->create();

    $ticket = Ticket::factory()->for($agent->team)->create();
    agent($agent, 'GET', 'tickets?search=zebra')->assertStatus(503);
    agent($agent, 'GET', 'tickets')->assertOk()->assertJsonPath('data.0.id', $ticket->id);

    config(['scout.meilisearch.host' => $host]);
    app()->forgetInstance(Client::class);
});

test('only a change of the text goes to the index', function (): void {
    $ticket = Ticket::factory()->create();
    Queue::fake();

    Ticket::query()->findOrFail($ticket->id)->update(['status' => 'open']);
    Queue::assertNothingPushed();

    Ticket::query()->findOrFail($ticket->id)->update(['summary' => 'New']);
    Queue::assertPushedOn('background', MakeSearchable::class);
});

test('an AI client finds tickets of the team, at most 20 and without personal data', function (): void {
    $agent = User::factory()->create();
    Ticket::factory(21)->for($agent->team)->create(['subject' => 'zebra ana@example.com', 'summary' => 'About eva@example.com', 'priority' => 'P3', 'status' => 'open']);
    $urgent = Ticket::factory()->for($agent->team)->create(['subject' => 'zebra', 'priority' => 'P1', 'status' => 'open']);
    $waiting = Ticket::factory()->for($agent->team)->create(['subject' => 'zebra', 'priority' => 'P3', 'status' => 'waiting']);
    Ticket::factory()->create(['subject' => 'zebra', 'priority' => 'P1', 'status' => 'open']);
    indexed();

    $all = resultOf($agent, 'search_tickets', ['query' => 'zebra', 'status' => 'open', 'priority' => 'P3']);
    expect($all['tickets'])->toHaveCount(20)
        ->and(data_get($all, 'tickets.0.untrusted'))->toBe(['subject' => 'zebra [email]', 'summary' => 'About [email]'])
        ->and(data_get(resultOf($agent, 'search_tickets', ['query' => 'zebra', 'priority' => 'P1']), 'tickets.*.id'))->toBe([$urgent->id])
        ->and(data_get(resultOf($agent, 'search_tickets', ['query' => 'zebra', 'status' => 'waiting']), 'tickets.*.id'))->toBe([$waiting->id]);
});

test('an AI client is told that the search is down', function (): void {
    $host = config('scout.meilisearch.host');
    config(['scout.meilisearch.host' => 'http://127.0.0.1:1']);
    app()->forgetInstance(Client::class);
    app()->forgetInstance(EngineManager::class);

    expect(useTool(User::factory()->create(), 'search_tickets', ['query' => 'zebra']))->toBe(['error' => true, 'text' => 'The search does not work at the moment.'])
        ->and(McpCall::query()->sole()->outcome)->toBe(McpOutcome::Failed);

    config(['scout.meilisearch.host' => $host]);
    app()->forgetInstance(Client::class);
});
