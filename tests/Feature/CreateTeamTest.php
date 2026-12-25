<?php

use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\travel;
use function Pest\Laravel\withToken;

beforeEach(function (): void {
    Queue::fake();
});

function createTeam(string $email = 'ana@acme.example'): int
{
    return Artisan::call('team:create', ['name' => 'Acme', 'agent-name' => 'Ana', 'agent-email' => $email]);
}

test('the printed secret and token work, and the token for 90 days', function (): void {
    expect(createTeam())->toBe(0);
    $output = Artisan::output();
    preg_match('/^Webhook secret: (.+)$/m', $output, $secret);
    preg_match('/^API token: (.+)$/m', $output, $token);

    $team = Team::sole();
    expect($team->webhook_secret)->toBe($secret[1] ?? null)
        ->and($team->getRawOriginal('webhook_secret'))->not->toContain('whsec_');

    deliver($team)->assertStatus(202);
    $url = '/api/tickets/'.Ticket::sole()->id;
    travel(89)->days();
    withToken($token[1] ?? '')->get($url)->assertOk();
    travel(2)->days();
    app('auth')->forgetGuards();
    withToken($token[1] ?? '')->get($url)->assertUnauthorized();
});

test('every team gets another secret', function (): void {
    createTeam('ana@acme.example');
    createTeam('eva@acme.example');

    expect(Team::all()->pluck('webhook_secret')->unique())->toHaveCount(2);
});

test('an address that is already used creates nothing', function (): void {
    User::factory()->create(['email' => 'ana@acme.example']);

    expect(createTeam())->toBe(1);

    assertDatabaseCount('teams', 1);
});
