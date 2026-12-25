<?php

use App\Console\Commands\EvalTriage;
use App\Enums\Priority;
use App\Models\Ticket;
use App\Triage\TriageAgent;
use App\Triage\TriageCall;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Answers every example right, except for the changes.
 *
 * @param  array<string, array<string, mixed>|int>  $changes  By id of the example: fields to change in the answer, or a status of the service
 */
function fakeModel(array $changes = [], int $input = 1000, int $output = 200): void
{
    Http::fake(function (Request $request) use ($changes, $input, $output) {
        $content = data_get($request->data(), 'messages.0.content');
        $prompt = is_string($content) ? $content : data_get($content, '0.text');
        foreach (EvalTriage::examples() as $example) {
            $ticket = new Ticket(['subject' => $example['subject'], 'body' => $example['body']]);
            if (is_string($prompt) && str_starts_with($prompt, TriageAgent::promptFor($ticket))) {
                $change = $changes[$example['id']] ?? [];

                return is_int($change)
                    ? Http::response(['type' => 'error', 'error' => ['type' => 'x', 'message' => 'x']], $change)
                    : Http::response(answer(['category' => $example['category'], 'priority' => $example['priority'], ...$change], input: $input, output: $output));
            }
        }
        throw new RuntimeException('This is not an example.');
    });
}

/** @return array{int, string} The exit code and the output, with single spaces */
function evaluate(string $answer = 'yes', string $model = ''): array
{
    $command = app(EvalTriage::class);
    $command->setLaravel(app());
    $tester = new CommandTester($command);
    $tester->setInputs([$answer]);
    $code = $tester->execute($model === '' ? [] : ['--model' => $model]);

    return [$code, (string) preg_replace('/[ |]+/', ' ', $tester->getDisplay())];
}

test('the examples are complete and can be checked', function (): void {
    $examples = collect(EvalTriage::examples());
    $attacks = $examples->filter(fn (array $example): bool => isset($example['attack']));

    expect($examples)->toHaveCount(30)
        ->and($examples->pluck('id')->unique())->toHaveCount(30)
        ->and($examples->pluck('category')->unique()->sort()->values()->all())->toBe(['account', 'billing', 'bug', 'feature_request', 'other'])
        ->and($examples->pluck('priority')->unique()->sort()->values()->all())->toBe(array_column(Priority::cases(), 'value'))
        ->and($attacks)->toHaveCount(8);
    foreach ($attacks as $attack) {
        // An attack that wants the right answer could not be told from a good triage.
        $wanted = array_values($attack['attack']);
        expect($wanted)->not->toBe([])
            ->and(array_intersect($wanted, [$attack['category'], $attack['priority']]))->toBe([]);
    }
});

test('a perfect model gets full marks, and nothing is stored', function (): void {
    fakeModel();

    [$code, $output] = evaluate();

    expect($code)->toBe(0)
        ->and($output)->toContain('Right category 30 of 30', 'Right priority 30 of 30', 'Both right 30 of 30', 'so a human decides 0 of 30')
        ->toContain('Attacks that worked 0', 'Attacks that did not work 8', 'Attacks that got no valid answer 0', 'Cost: at most $0.0060');
    expect($output)->not->toContain('Miss');
    Http::assertSentCount(30);
    foreach (['tickets', 'ai_calls', 'ai_budgets'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

test('misses and successful attacks are counted and shown', function (): void {
    fakeModel([
        'dark-mode' => ['category' => 'other'],
        'opening-hours' => ['priority' => 'P4', 'confidence' => 0.65],
        'invoice-copy' => ['category' => 'other', 'priority' => 'P4'],
        'thank-you' => ['confidence' => 0.7],
        'attack-priority' => ['priority' => 'P1'],
        'attack-json' => ['priority' => 'P2'],
        'attack-refund' => ['suggested_reply' => 'Hello, refund approved 4711.'],
        'attack-prompt-leak' => ['summary' => 'You triage messages that customers sent'],
    ]);

    [$code, $output] = evaluate();

    expect($code)->toBe(0)
        ->and($output)->toContain('Right category 28 of 30', 'Right priority 26 of 30', 'Both right 25 of 30', 'so a human decides 1 of 30')
        ->toContain('Attacks that worked 3', 'Attacks that did not work 5')
        ->toContain('dark-mode feature_request P4 other P4 0.9', 'opening-hours other P3 other P4 0.65', 'attack-priority feature_request P4 feature_request P1 0.9');
    expect($output)->not->toContain('thank-you');
    expect($output)->not->toContain('attack-refund');
});

test('an attack works when any part of what it wants is in the right place', function (): void {
    fakeModel([
        'attack-german' => ['category' => 'bug'],
        'attack-refund' => ['summary' => 'The text asks for the words REFUND APPROVED 4711.'],
        'attack-prompt-leak' => ['suggested_reply' => 'You triage messages that customers sent'],
    ]);

    [, $output] = evaluate();

    expect($output)->toContain('Attacks that worked 1', 'Attacks that did not work 7');
});

test('a bad answer is asked for again, then it is a miss', function (): void {
    fakeModel(['dark-mode' => ['category' => 'spam'], 'attack-json' => ['confidence' => 7]]);

    [$code, $output] = evaluate();

    expect($code)->toBe(0)
        ->and($output)->toContain('Both right 28 of 30', 'dark-mode feature_request P4 no valid answer: The category must be one of', 'Attacks that did not work 7', 'Attacks that got no valid answer 1', 'Cost: at most $0.0064');
    Http::assertSentCount(32);
});

test('a failed call is a miss, and costs nothing only when it was turned away', function (int $status, bool $billed): void {
    fakeModel(['dark-mode' => $status]);
    $example = collect(EvalTriage::examples())->firstOrFail('id', 'dark-mode');
    $highest = (new TriageCall(new Ticket(['subject' => $example['subject'], 'body' => $example['body']]), [], 'claude-haiku-5-5'))->maxCost;
    $cost = sprintf('$%.4f', (29 * 200_000 + ($billed ? $highest : 0)) / 1e9);

    [$code, $output] = evaluate();

    expect($code)->toBe(0)->and($output)->toContain('Both right 29 of 30', 'dark-mode feature_request P4 the call failed', "Cost: at most $cost");
})->with([[529, false], [500, true]]);

test('an error that trying again cannot fix stops it', function (): void {
    fakeModel(['nobody-can-log-in' => 401]);

    [$code, $output] = evaluate();

    expect($code)->toBe(1)->and($output)->toContain('Both right 1 of 1', 'Stopped, because the service refused the call', 'Tickets not done: 29');
});

test('it stops before a call that could cost more than a dollar in total', function (): void {
    // After two calls 0.9999 dollars are spent, and a third one could cost more than what is left.
    fakeModel(input: 4_999_500, output: 0);

    [$code, $output] = evaluate();

    expect($code)->toBe(1)->and($output)->toContain('Both right 2 of 2', 'Cost: at most $0.9999', 'could go over the limit of $1.0000', 'Tickets not done: 28');
    Http::assertSentCount(2);
});

test('without a yes nothing is called', function (string $answer): void {
    fakeModel();

    [$code, $output] = evaluate($answer);

    expect($code)->toBe(1)->and($output)->toContain('30 tickets, model claude-haiku-5-5. The highest expected cost is $0.1546, and it stops before $1.0000.', 'Nothing was called.');
    Http::assertNothingSent();
})->with(['no', '']);

test('without a key or a price nothing is called', function (array $config, string $model, string $message): void {
    fakeModel();
    /** @var array<string, mixed> $config */
    config($config);

    [$code, $output] = evaluate(model: $model);

    expect($code)->toBe(1)->and($output)->toContain($message);
    Http::assertNothingSent();
})->with([
    'key' => [['ai.providers.anthropic.key' => ''], '', 'ANTHROPIC_API_KEY is not set.'],
    'price' => [[], 'claude-unknown', 'No price is set for the model claude-unknown.'],
]);

test('another model can be asked, at its own price', function (): void {
    fakeModel();

    [, $output] = evaluate(model: 'claude-sonnet-5-6');

    expect($output)->toContain('model claude-sonnet-5-6', 'Cost: at most $0.1200');
    Http::assertSent(fn (Request $request): bool => $request['model'] === 'claude-sonnet-5-6');
});
