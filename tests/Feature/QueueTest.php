<?php

use App\Enums\AiCallOutcome;
use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Jobs\TriageTicket;
use App\Models\AiCall;
use App\Models\Team;
use App\Models\Ticket;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

use function Pest\Laravel\travel;

// These tests use the real queue in Redis and a real worker, which takes one job at a time.
beforeEach(function (): void {
    config(['queue.default' => 'redis', 'queue.connections.redis.queue' => 'test-'.Str::random()]);
});

/** Lets the worker take one job, if one is ready. */
function work(): void
{
    Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
}

test('three failures leave the ticket to a human, with a pause after each', function (): void {
    Http::fake(fn () => Http::failedConnection('timeout'));
    $ticket = Ticket::factory()->create();
    TriageTicket::dispatch($ticket);

    $calls = [];
    foreach ([0, 9, 1, 59, 1] as $seconds) {
        travel($seconds)->seconds();
        work();
        $calls[] = AiCall::count();
    }

    expect($calls)->toBe([1, 1, 2, 2, 3])
        ->and($ticket->refresh()->only('status', 'needs_human_reason'))->toBe([
            'status' => TicketStatus::NeedsHuman, 'needs_human_reason' => NeedsHumanReason::AiUnavailable,
        ])
        ->and(Queue::size())->toBe(0);
});

test('a failure can be followed by an answer', function (int $error): void {
    Http::fakeSequence('https://api.anthropic.com/*')->push([], $error)->push([], $error)->push(answer());
    $ticket = Ticket::factory()->create();
    TriageTicket::dispatch($ticket);

    foreach ([0, 10, 60] as $seconds) {
        travel($seconds)->seconds();
        work();
    }

    expect($ticket->refresh()->status)->toBe(TicketStatus::Triaged)
        ->and(AiCall::orderBy('id')->pluck('outcome')->all())->toBe([AiCallOutcome::Failed, AiCallOutcome::Failed, AiCallOutcome::Valid]);
})->with([408, 409, 429, 500, 503, 529]);

test('an error that will not go away is not tried again', function (int $error, string $message): void {
    Http::fake(fn () => Http::response(['error' => ['message' => $message]], $error));
    $ticket = Ticket::factory()->create();
    TriageTicket::dispatch($ticket);
    work();

    expect($ticket->refresh()->needs_human_reason)->toBe(NeedsHumanReason::AiUnavailable)
        ->and(Queue::size())->toBe(0);
    Http::assertSentCount(1);
})->with([
    [400, 'Invalid request'], [401, 'Invalid key'], [403, 'Not allowed'], [404, 'No such model'], [413, 'Too large'],
    'no credit' => [400, 'Your credit balance is too low to access the Anthropic API.'],
]);

test('a missing setting is not tried again', function (string $setting, ?string $value): void {
    config([$setting => $value]);
    TriageTicket::dispatch(Ticket::factory()->create());
    work();

    expect(Queue::size())->toBe(0);
})->with([['ai.providers.anthropic.key', null], ['triage.model', 'claude-unknown']]);

test('a call is stored before it starts', function (): void {
    $during = null;
    Http::fake(function () use (&$during) {
        $during = AiCall::sole()->outcome;

        return Http::response(answer());
    });
    TriageTicket::dispatch(Ticket::factory()->create());
    work();

    expect($during)->toBe(AiCallOutcome::Started);
});

test('a crash of the worker counts as a failure', function (): void {
    config(['queue.connections.redis.retry_after' => 180]);
    Http::fake(fn () => Http::failedConnection('timeout'));
    $ticket = Ticket::factory()->create();
    TriageTicket::dispatch($ticket);

    // What a killed worker leaves behind: a job that is taken but never finished, and the mark of a running job.
    cache()->put('job-processing:'.Queue::pop()?->uuid(), true, 86_400);
    foreach ([179, 2, 60] as $seconds) {
        travel($seconds)->seconds();
        work();
    }

    expect($ticket->refresh()->needs_human_reason)->toBe(NeedsHumanReason::AiUnavailable)
        ->and(AiCall::count())->toBe(2);
});

test('a triage that did not start in 30 minutes is given up', function (int $minutes, TicketStatus $status, ?NeedsHumanReason $reason): void {
    fakeAi(answer());
    $ticket = Ticket::factory()->create();
    TriageTicket::dispatch($ticket);

    travel($minutes)->minutes();
    work();

    expect($ticket->refresh()->only('status', 'needs_human_reason'))->toBe(['status' => $status, 'needs_human_reason' => $reason]);
})->with([
    [29, TicketStatus::Triaged, null],
    [31, TicketStatus::NeedsHuman, NeedsHumanReason::NotTriaged],
]);

test('a team that is over its limit waits, and this is not a failure', function (): void {
    config(['triage.per_minute' => 1]);
    fakeAi(answer(), answer());
    [$first, $second] = Ticket::factory(2)->for(Team::factory())->create();
    $other = Ticket::factory()->create();
    foreach ([$first, $second, $other] as $ticket) {
        TriageTicket::dispatch($ticket);
        work();
    }

    // The second one waits, and the other team is not held up.
    expect([$first->refresh()->status, $second->refresh()->status, $other->refresh()->status])
        ->toBe([TicketStatus::Triaged, TicketStatus::New, TicketStatus::Triaged])
        ->and(Queue::size())->toBe(1);

    // More waits than failures are allowed.
    for ($i = 0; $i < 5; $i++) {
        travel(70)->seconds();
        work();
    }
    expect($second->refresh()->status)->toBe(TicketStatus::New)->and(Queue::size())->toBe(1);
});

test('a ticket waits in the queue only once', function (): void {
    $ticket = Ticket::factory()->create();
    TriageTicket::dispatch($ticket);
    TriageTicket::dispatch($ticket);
    TriageTicket::dispatch(Ticket::factory()->create());

    expect(Queue::size())->toBe(2);

    // The lock ends, so a job that was lost cannot block its ticket for ever.
    travel(34)->minutes();
    TriageTicket::dispatch($ticket);
    expect(Queue::size())->toBe(2);
    travel(2)->minutes();
    TriageTicket::dispatch($ticket);
    expect(Queue::size())->toBe(3);
});

test('no more than 30 triages a minute, by default', function (): void {
    expect(config('triage.per_minute'))->toBe(30);
});

test('a job has time to finish before another worker gets it', function (): void {
    $job = new TriageTicket(Ticket::factory()->create());
    $call = config()->integer('triage.timeout');

    // Two answers, each with one more try by the SDK after at most 10 seconds.
    expect($job->timeout)->toBeGreaterThan(2 * ($call + 10 + $call))
        ->and(config('horizon.defaults.triage.timeout'))->toBeGreaterThan($job->timeout)
        ->and(config('queue.connections.redis.retry_after'))->toBeGreaterThan(config()->integer('horizon.defaults.triage.timeout'));
});
