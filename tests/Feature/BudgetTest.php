<?php

use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Models\Team;
use App\Models\Ticket;
use App\Triage\BudgetReservation;
use App\Triage\TriageAgent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\travelTo;

/** The highest possible cost of the first call for a ticket. */
function maxCost(Ticket $ticket): int
{
    return (new TriageAgent($ticket->team->categories))->maxInputTokens(TriageAgent::promptFor($ticket)) * 100 + 4096 * 500;
}

/** @return list<mixed> */
function used(Team $team): array
{
    return array_values(DB::table('ai_budgets')->where('team_id', $team->id)->orderBy('day')->pluck('used_nano_usd')->all());
}

test('a team can spend one dollar a day', function (): void {
    expect(Team::factory()->create()->refresh()->daily_budget_nano_usd)->toBe(1_000_000_000);
});

test('a call needs a budget for its highest possible cost', function (int $missing, TicketStatus $status, ?NeedsHumanReason $reason, int $calls): void {
    fakeAi(answer());
    $ticket = Ticket::factory()->create();
    $ticket->team->update(['daily_budget_nano_usd' => maxCost($ticket) - $missing]);

    expect(triage($ticket)->only('status', 'needs_human_reason'))->toBe(['status' => $status, 'needs_human_reason' => $reason]);
    Http::assertSentCount($calls);
})->with([
    'just enough' => [0, TicketStatus::Triaged, null, 1],
    'too little' => [1, TicketStatus::NeedsHuman, NeedsHumanReason::BudgetExceeded, 0],
]);

test('the highest possible cost covers the longest message', function (): void {
    fakeAi(answer());
    $ticket = Ticket::factory()->create(['subject' => str_repeat('😀', 255), 'body' => str_repeat('😀', 50_000)]);
    triage($ticket);

    // There cannot be more tokens than bytes. The rules and the schema are input too.
    Http::assertSent(function (Request $request) use ($ticket): bool {
        $system = $request['system'];
        $schema = json_encode(data_get($request->data(), 'output_config.format'), JSON_THROW_ON_ERROR);

        return is_string($system) && $request['max_tokens'] === 4096
            && maxCost($ticket) >= (strlen(prompt()) + strlen($system) + strlen($schema)) * 100 + 4096 * 500;
    });
});

test('after the call only its real cost is used', function (): void {
    fakeAi(answer(['category' => 'wrong'], input: 1000, output: 100), answer(input: 2000, output: 200));
    $ticket = triage(Ticket::factory()->create());

    expect(used($ticket->team))->toBe([1000 * 100 + 100 * 500 + 2000 * 100 + 200 * 500]);
});

test('a second answer needs a budget too', function (): void {
    fakeAi(answer(['category' => 'wrong']), answer());
    $ticket = Ticket::factory()->create();
    $ticket->team->update(['daily_budget_nano_usd' => maxCost($ticket) + 1000]);

    expect(triage($ticket)->needs_human_reason)->toBe(NeedsHumanReason::BudgetExceeded);
    Http::assertSentCount(1);
});

test('money stays reserved when it is not known whether a call is billed', function (int|string $error, bool $stays): void {
    Http::fake(fn () => is_int($error) ? Http::response(['error' => ['message' => 'No']], $error) : Http::failedConnection($error));
    $ticket = Ticket::factory()->create();
    $max = maxCost($ticket);
    triage($ticket);

    expect(used($ticket->team))->toBe([$stays ? $max : 0]);
})->with([['timeout', true], [500, true], [504, true], [400, false], [401, false], [429, false], [529, false]]);

test('every team and every day in UTC has its own budget', function (): void {
    fakeAi(answer(), answer(), answer());
    $ticket = Ticket::factory()->create();
    $ticket->team->update(['daily_budget_nano_usd' => maxCost($ticket) + 10_000]);

    travelTo('2026-12-25 23:59:59');
    triage($ticket);
    $late = triage(Ticket::factory()->for($ticket->team)->create(['subject' => 'a', 'body' => 'a']));
    $other = triage(Ticket::factory()->create());
    travelTo('2026-12-26 00:00:00');
    $next = triage(Ticket::factory()->for($ticket->team)->create(['subject' => 'a', 'body' => 'a']));

    expect([$late->status, $other->status, $next->status])->toBe([TicketStatus::NeedsHuman, TicketStatus::Triaged, TicketStatus::Triaged])
        ->and(used($ticket->team))->toBe([450_000, 450_000]);
});

test('processes that reserve at the same time do not get more than the budget', function (): void {
    // Other processes cannot see what the transaction of this test wrote, so this uses a connection of its own.
    config(['database.connections.committed' => config('database.connections.mysql')]);
    $committed = DB::connection('committed');
    $teamId = $committed->table('teams')->insertGetId(['name' => 'Race', 'webhook_secret' => '', 'daily_budget_nano_usd' => 10]);
    $team = Team::on('committed')->findOrFail($teamId);

    $children = [];
    for ($i = 0; $i < 8; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            // A child needs a new connection, and must end without closing the ones it shares with its parent.
            config(['database.connections.child' => config('database.connections.mysql'), 'database.default' => 'child']);
            for ($day = 0; $day < 200; $day++) {
                // Every day has money for one, so the processes meet at the limit 200 times.
                travelTo(Carbon::parse('2027-01-01')->addDays($day));
                BudgetReservation::make($team, 10);
            }
            posix_kill(posix_getpid(), SIGKILL);
        }
        $children[] = $pid;
    }
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $used = $committed->table('ai_budgets')->where('team_id', $teamId)->pluck('used_nano_usd')->all();
    $committed->table('ai_budgets')->where('team_id', $teamId)->delete();
    $committed->table('teams')->where('id', $teamId)->delete();
    expect($used)->toBe(array_fill(0, 200, 10));
});
