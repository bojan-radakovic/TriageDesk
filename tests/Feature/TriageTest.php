<?php

use App\Enums\AiCallOutcome;
use App\Enums\NeedsHumanReason;
use App\Enums\Priority;
use App\Enums\TicketStatus;
use App\Models\AiCall;
use App\Models\Team;
use App\Models\Ticket;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\assertDatabaseHas;

test('a valid answer triages the ticket and stores the exact cost', function (): void {
    fakeAi(answer(input: 1500, output: 600));
    $ticket = triage(Ticket::factory()->create());

    assertDatabaseHas('tickets', [
        'id' => $ticket->id, 'status' => 'triaged', 'category' => 'billing', 'priority' => 'P2', 'language' => 'en',
        'summary' => 'The customer was charged twice.', 'suggested_reply' => 'Hello, which invoice is it about?',
        'triage_confidence' => 0.9, 'needs_human_reason' => null,
    ]);
    // 1500 * $0.10 and 600 * $0.50 per million tokens
    expect(AiCall::sole()->only('team_id', 'ticket_id', 'model', 'outcome', 'input_tokens', 'output_tokens', 'cost_nano_usd'))->toBe([
        'team_id' => $ticket->team_id, 'ticket_id' => $ticket->id, 'model' => 'claude-haiku-5-5', 'outcome' => AiCallOutcome::Valid,
        'input_tokens' => 1500, 'output_tokens' => 600, 'cost_nano_usd' => 450_000,
    ]);
});

test('the request sets the model, the limits and the categories of the team', function (): void {
    fakeAi(answer(['category' => 'returns']));
    triage(Ticket::factory()->for(Team::factory()->state(['categories' => ['returns', 'other']]))->create());

    Http::assertSent(fn (Request $request): bool => $request['model'] === 'claude-haiku-5-5'
        && $request['max_tokens'] === 4096
        && data_get($request->data(), 'output_config.effort') === 'low'
        && data_get($request->data(), 'output_config.format.type') === 'json_schema'
        && data_get($request->data(), 'output_config.format.schema.properties.category.enum') === ['returns', 'other']
        && data_get($request->data(), 'output_config.format.schema.properties.priority.enum') === ['P1', 'P2', 'P3', 'P4']
        && $request->hasHeader('x-api-key', 'fake'));
});

test('a call may take 30 seconds', function (): void {
    $timeout = null;
    Http::fake(function (Request $request, array $options) use (&$timeout) {
        $timeout = $options['timeout'] ?? null;

        return Http::response(answer());
    });

    triage(Ticket::factory()->create());

    expect($timeout)->toBe(30);
});

test('another model has another price', function (): void {
    config(['triage.model' => 'claude-sonnet-5-6']);
    fakeAi(answer(input: 1500, output: 600));
    triage(Ticket::factory()->create());

    expect(AiCall::sole()->only('model', 'cost_nano_usd'))->toBe(['model' => 'claude-sonnet-5-6', 'cost_nano_usd' => 9_000_000]);
    Http::assertSent(fn (Request $request): bool => $request['model'] === 'claude-sonnet-5-6');
});

test('an invalid answer is asked for once more, with what was wrong', function (): void {
    fakeAi(answer(['category' => 'refunds', 'confidence' => 7]), answer());

    expect(triage(Ticket::factory()->create())->status)->toBe(TicketStatus::Triaged)
        ->and(AiCall::orderBy('id')->pluck('outcome')->all())->toBe([AiCallOutcome::Invalid, AiCallOutcome::Valid])
        ->and(AiCall::sum('cost_nano_usd'))->toEqual(900_000)
        ->and(prompt(0))->not->toContain('previous answer')
        ->and(prompt(1))->toContain('previous answer')
        ->toContain('The category must be one of: billing, bug, account, feature_request, other.')
        ->toContain('confidence field must be between 0 and 1');
});

test('two answers that cannot be used leave the ticket to a human', function (array $answer, AiCallOutcome $outcome): void {
    /** @var array<string, mixed> $answer */
    fakeAi($answer, $answer);
    $ticket = triage(Ticket::factory()->create());

    expect($ticket->only('status', 'needs_human_reason', 'category', 'summary', 'suggested_reply'))->toBe([
        'status' => TicketStatus::NeedsHuman, 'needs_human_reason' => NeedsHumanReason::InvalidAnswer,
        'category' => null, 'summary' => null, 'suggested_reply' => null,
    ]);
    // They are billed too.
    expect(AiCall::pluck('outcome')->all())->toBe([$outcome, $outcome])
        ->and(AiCall::sum('cost_nano_usd'))->toEqual(900_000);
})->with([
    'an unknown category' => [fn (): array => answer(['category' => 'refunds']), AiCallOutcome::Invalid],
    'a category that is a list' => [fn (): array => answer(['category' => ['billing']]), AiCallOutcome::Invalid],
    'an unknown priority' => [fn (): array => answer(['priority' => 'P5']), AiCallOutcome::Invalid],
    'a language that is not a code' => [fn (): array => answer(['language' => 'English']), AiCallOutcome::Invalid],
    'no summary' => [fn (): array => answer(['summary' => ' ']), AiCallOutcome::Invalid],
    'a long summary' => [fn (): array => answer(['summary' => str_repeat('a', 501)]), AiCallOutcome::Invalid],
    'no reply' => [fn (): array => answer(['suggested_reply' => '']), AiCallOutcome::Invalid],
    'a long reply' => [fn (): array => answer(['suggested_reply' => str_repeat('a', 5001)]), AiCallOutcome::Invalid],
    'a confidence over 1' => [fn (): array => answer(['confidence' => 1.01]), AiCallOutcome::Invalid],
    'a negative confidence' => [fn (): array => answer(['confidence' => -0.01]), AiCallOutcome::Invalid],
    'no confidence' => [fn (): array => answer(['confidence' => null]), AiCallOutcome::Invalid],
    'no JSON' => [fn (): array => answer('Sure, I can help!'), AiCallOutcome::Invalid],
    'nothing' => [fn (): array => answer(''), AiCallOutcome::Invalid],
    'an unknown stop reason' => [fn (): array => answer(stopReason: 'schema_enforcement_failed'), AiCallOutcome::Invalid],
    // With complete content, so that only the stop reason tells.
    'a refusal' => [fn (): array => answer(stopReason: 'refusal'), AiCallOutcome::Refused],
    'a refusal without content' => [fn (): array => answer('', 'refusal'), AiCallOutcome::Refused],
    'a cut off answer' => [fn (): array => answer(stopReason: 'max_tokens'), AiCallOutcome::CutOff],
    'half an answer' => [fn (): array => answer('{"category":"bil', 'max_tokens'), AiCallOutcome::CutOff],
]);

test('the longest answer fits, and the case of letters does not matter', function (): void {
    fakeAi(answer([
        'category' => 'Billing', 'priority' => 'p1', 'language' => 'SR', 'confidence' => 1,
        'summary' => str_repeat('😀', 500), 'suggested_reply' => str_repeat('😀', 5000),
    ]));

    triage(Ticket::factory()->create());

    assertDatabaseHas('tickets', [
        'status' => 'triaged', 'category' => 'billing', 'priority' => 'P1', 'language' => 'sr', 'triage_confidence' => 1,
        'summary' => str_repeat('😀', 500), 'suggested_reply' => str_repeat('😀', 5000),
    ]);
});

test('an unsure answer goes to a human, who still sees it', function (float $confidence, TicketStatus $status, ?NeedsHumanReason $reason): void {
    fakeAi(answer(['confidence' => $confidence]));
    $team = Team::factory()->create(['confidence_threshold' => 0.8]);

    $ticket = triage(Ticket::factory()->for($team)->create());

    expect($ticket->only('status', 'needs_human_reason', 'category', 'suggested_reply'))->toBe([
        'status' => $status, 'needs_human_reason' => $reason,
        'category' => 'billing', 'suggested_reply' => 'Hello, which invoice is it about?',
    ]);
})->with([
    [0.79, TicketStatus::NeedsHuman, NeedsHumanReason::LowConfidence],
    [0.8, TicketStatus::Triaged, null],
]);

test('a new team has categories and a threshold of 0.7', function (): void {
    expect(Team::factory()->create()->refresh()->only('categories', 'confidence_threshold'))->toBe([
        'categories' => ['billing', 'bug', 'account', 'feature_request', 'other'], 'confidence_threshold' => 0.7,
    ]);
});

test('an error of the AI service leaves the ticket to a human', function (int|string $error): void {
    Http::fake(fn () => is_int($error)
        ? Http::response(['type' => 'error', 'error' => ['type' => 'error', 'message' => 'No']], $error)
        : Http::failedConnection($error));

    expect(triage(Ticket::factory()->create())->only('status', 'needs_human_reason'))->toBe([
        'status' => TicketStatus::NeedsHuman, 'needs_human_reason' => NeedsHumanReason::AiUnavailable,
    ]);
    // Whether it is billed is not known.
    expect(AiCall::sole()->only('outcome', 'cost_nano_usd'))->toBe(['outcome' => AiCallOutcome::Failed, 'cost_nano_usd' => null]);
})->with([400, 401, 429, 500, 529, 'timeout']);

test('without a key or a price the model is not called', function (string $setting, ?string $value): void {
    config([$setting => $value]);
    Http::fake();

    expect(triage(Ticket::factory()->create())->needs_human_reason)->toBe(NeedsHumanReason::AiUnavailable);
    Http::assertNothingSent();
})->with([
    ['ai.providers.anthropic.key', ''],
    ['ai.providers.anthropic.key', null],
    ['triage.model', 'claude-unknown'],
]);

test('a change by an agent during the triage stays', function (int $status): void {
    $ticket = Ticket::factory()->create();
    Http::fake(function () use ($ticket, $status) {
        Ticket::whereKey($ticket->id)->update(['status' => 'open', 'priority' => 'P4']);

        return Http::response($status === 200 ? answer() : [], $status);
    });

    expect(triage($ticket)->only('status', 'priority', 'category', 'needs_human_reason'))->toBe([
        'status' => TicketStatus::Open, 'priority' => Priority::P4, 'category' => null, 'needs_human_reason' => null,
    ]);
})->with(['a valid answer' => 200, 'an error' => 500]);

test('a ticket that is no longer new is not sent to the model', function (): void {
    Http::fake();

    triage(Ticket::factory()->create(['status' => 'open']));

    Http::assertNothingSent();
});

test('the triage changes no other ticket', function (): void {
    $other = Ticket::factory()->create();
    fakeAi(answer());

    triage(Ticket::factory()->create());

    expect($other->refresh()->status)->toBe(TicketStatus::New);
});
