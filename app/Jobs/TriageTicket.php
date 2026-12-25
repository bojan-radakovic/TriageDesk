<?php

namespace App\Jobs;

use App\Enums\AiCallOutcome;
use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Models\AiCall;
use App\Models\Ticket;
use App\Triage\BudgetReservation;
use App\Triage\NotConfigured;
use App\Triage\TriageAgent;
use App\Triage\TriageResult;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\RateLimitedWithRedis;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\Data\FinishReason;
use Throwable;

#[CountCrashesAsExceptions]
class TriageTicket implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const int MAX_ANSWERS = 2;

    private const int MAX_MINUTES = 30;

    /** Failures: errors of the AI service and crashes. Waiting for the rate limit is not one. */
    public int $maxExceptions = 3;

    /**
     * Longer than two calls, each of which may wait 10 seconds and be sent again by the SDK: 2 * (30 + 10 + 30).
     * Horizon stops a job after 160 seconds, and after 180 (REDIS_QUEUE_RETRY_AFTER) another worker gets it.
     */
    public int $timeout = 150;

    /** Longer than a job lives. It only saves work: a result is stored once, whatever happens. */
    public int $uniqueFor = (self::MAX_MINUTES + 5) * 60;

    public function __construct(private readonly Ticket $ticket) {}

    public function uniqueId(): string
    {
        return (string) $this->ticket->id;
    }

    /** Replaces the limit of attempts, because a job that waits for the rate limit is attempted many times. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::MAX_MINUTES);
    }

    /** @return array<mixed> Seconds to wait after the first failure and after the next one */
    public function backoff(): array
    {
        return config()->array('triage.backoff');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RateLimitedWithRedis('triage')];
    }

    public function teamId(): int
    {
        return $this->ticket->team_id;
    }

    public function handle(): void
    {
        if ($this->ticket->status !== TicketStatus::New) {
            return;
        }

        try {
            $this->triage();
        } catch (Throwable $e) {
            if (! $this->isPermanent($e)) {
                throw $e;
            }

            report($e);
            $this->fail($e);
        }
    }

    public function failed(?Throwable $e): void
    {
        // The 30 minutes are over, or the worker crashed three times.
        $gaveUp = $e instanceof MaxAttemptsExceededException && ! $e instanceof TimeoutExceededException;

        $this->leaveToHuman($gaveUp ? NeedsHumanReason::NotTriaged : NeedsHumanReason::AiUnavailable);
    }

    private function triage(): void
    {
        $errors = [];
        for ($i = 0; $i < self::MAX_ANSWERS; $i++) {
            $result = $this->ask($errors);

            if ($result instanceof TriageResult) {
                $this->store($result);

                return;
            }
            if ($result instanceof NeedsHumanReason) {
                $this->leaveToHuman($result);

                return;
            }

            $errors = $result;
        }

        $this->leaveToHuman(NeedsHumanReason::InvalidAnswer);
    }

    /**
     * @param  list<string>  $previousErrors
     * @return TriageResult|NeedsHumanReason|list<string> The result, why there was no call, or what is wrong with the answer
     */
    private function ask(array $previousErrors): TriageResult|NeedsHumanReason|array
    {
        $model = config()->string('triage.model');
        $price = config()->array('triage.prices')[$model] ?? null;
        if (! is_array($price) || ! is_int($price['input'] ?? null) || ! is_int($price['output'] ?? null)) {
            throw new NotConfigured("No price is set for the model $model.");
        }
        if (blank(config('ai.providers.anthropic.key'))) {
            throw new NotConfigured('ANTHROPIC_API_KEY is not set.');
        }

        $team = $this->ticket->team;
        $agent = new TriageAgent($team->categories);
        $prompt = TriageAgent::promptFor($this->ticket, $previousErrors);

        $reservation = BudgetReservation::make(
            $team, $agent->maxInputTokens($prompt) * $price['input'] + TriageAgent::MAX_OUTPUT_TOKENS * $price['output'],
        );
        if ($reservation === null) {
            return NeedsHumanReason::BudgetExceeded;
        }

        // Stored before the call, so a call during which the worker dies leaves a trace too.
        $call = AiCall::create([
            'team_id' => $team->id, 'ticket_id' => $this->ticket->id, 'model' => $model, 'outcome' => AiCallOutcome::Started,
        ]);

        try {
            $response = $agent->prompt($prompt, provider: 'anthropic', model: $model, timeout: config()->integer('triage.timeout'));
        } catch (Throwable $e) {
            $call->update(['outcome' => AiCallOutcome::Failed]);
            if ($this->wasTurnedAway($e)) {
                $reservation->settle(0);
            }

            throw $e;
        }

        $cost = $response->usage->inputTokens * $price['input'] + $response->usage->outputTokens * $price['output'];
        $reservation->settle($cost);

        $result = match ($response->steps->last()?->finishReason) {
            FinishReason::Stop => $this->check($response->toArray(), $team->categories),
            FinishReason::ContentFilter => AiCallOutcome::Refused,
            FinishReason::Length => AiCallOutcome::CutOff,
            default => AiCallOutcome::Invalid,
        };

        $call->update([
            'outcome' => match (true) {
                $result instanceof TriageResult => AiCallOutcome::Valid,
                $result instanceof AiCallOutcome => $result,
                default => AiCallOutcome::Invalid,
            },
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
            'cost_nano_usd' => $cost,
        ]);

        return $result instanceof AiCallOutcome ? ['It was not complete.'] : $result;
    }

    /** Whether trying again would only bring the same error. */
    private function isPermanent(Throwable $e): bool
    {
        $status = $this->statusOf($e);

        return $e instanceof NotConfigured
            || ($status !== null && $status < 500 && ! in_array($status, [408, 409, 429], true));
    }

    /** Whether the service answered without starting to work, so nothing is billed. After a timeout that is not known. */
    private function wasTurnedAway(Throwable $e): bool
    {
        $status = $this->statusOf($e);

        return $status !== null && ($status < 500 || $status === 529);
    }

    private function statusOf(Throwable $e): ?int
    {
        $http = $e instanceof RequestException ? $e : $e->getPrevious();

        return $http instanceof RequestException ? $http->response->status() : null;
    }

    /**
     * @param  array<mixed>  $answer
     * @param  list<string>  $categories
     * @return TriageResult|list<string>
     */
    private function check(array $answer, array $categories): TriageResult|array
    {
        try {
            return TriageResult::fromAnswer($answer, $categories);
        } catch (ValidationException $e) {
            return array_values(array_filter(Arr::flatten($e->errors()), is_string(...)));
        }
    }

    private function store(TriageResult $result): void
    {
        $unsure = $result->confidence < $this->ticket->team->confidence_threshold;

        $this->updateIfNew([
            'status' => $unsure ? TicketStatus::NeedsHuman : TicketStatus::Triaged,
            'needs_human_reason' => $unsure ? NeedsHumanReason::LowConfidence : null,
            'category' => $result->category,
            'priority' => $result->priority,
            'language' => $result->language,
            'summary' => $result->summary,
            'suggested_reply' => $result->suggestedReply,
            'triage_confidence' => $result->confidence,
        ]);
    }

    private function leaveToHuman(NeedsHumanReason $reason): void
    {
        $this->updateIfNew(['status' => TicketStatus::NeedsHuman, 'needs_human_reason' => $reason]);
    }

    /**
     * An agent may have changed the ticket while the model was working. Then the agent's change stays.
     *
     * @param  array<string, mixed>  $values
     */
    private function updateIfNew(array $values): void
    {
        Ticket::query()->whereKey($this->ticket->id)->where('status', TicketStatus::New)->update($values);
    }
}
