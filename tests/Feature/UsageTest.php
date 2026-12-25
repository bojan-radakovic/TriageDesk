<?php

use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\travelTo;

function aiCall(Team $team, string $day, ?int $input, ?int $output, ?int $cost): void
{
    DB::table('ai_calls')->insert([
        'team_id' => $team->id, 'ticket_id' => Ticket::factory()->for($team)->create()->id, 'model' => 'm', 'outcome' => $cost === null ? 'failed' : 'valid',
        'input_tokens' => $input, 'output_tokens' => $output, 'cost_nano_usd' => $cost, 'created_at' => $day, 'updated_at' => $day,
    ]);
}

test('the usage is counted per day, for the own team', function (): void {
    travelTo('2026-12-30 12:00:00');
    $other = Team::factory()->create();
    $agent = User::factory()->create();
    aiCall($agent->team, '2026-12-30 00:00:00', 1000, 200, 200_000);
    aiCall($agent->team, '2026-12-30 11:00:00', 10, 2, 2000);
    aiCall($agent->team, '2026-12-29 23:59:59', null, null, null);
    aiCall($agent->team, '2026-12-01 00:00:00', 1, 2, 3);
    aiCall($agent->team, '2026-11-30 23:59:59', 1, 2, 3);
    aiCall($other, '2026-12-30 11:00:00', 5, 5, 5);
    DB::table('ai_budgets')->insert([
        ['team_id' => $other->id, 'day' => '2026-12-30', 'used_nano_usd' => 9],
        ['team_id' => $agent->team_id, 'day' => '2026-12-29', 'used_nano_usd' => 7],
        ['team_id' => $agent->team_id, 'day' => '2026-12-30', 'used_nano_usd' => 202_000],
    ]);

    agent($agent, 'GET', 'usage')->assertOk()->assertExactJson([
        'data' => [
            ['day' => '2026-12-30', 'calls' => 2, 'input_tokens' => 1010, 'output_tokens' => 202, 'cost_nano_usd' => 202_000],
            ['day' => '2026-12-29', 'calls' => 1, 'input_tokens' => 0, 'output_tokens' => 0, 'cost_nano_usd' => 0],
            ['day' => '2026-12-01', 'calls' => 1, 'input_tokens' => 1, 'output_tokens' => 2, 'cost_nano_usd' => 3],
        ],
        'budget' => ['daily_nano_usd' => 1_000_000_000, 'used_today_nano_usd' => 202_000],
    ]);
});

test('a team without calls has used nothing', function (): void {
    agent(User::factory()->create(), 'GET', 'usage')->assertOk()
        ->assertExactJson(['data' => [], 'budget' => ['daily_nano_usd' => 1_000_000_000, 'used_today_nano_usd' => 0]]);
});
