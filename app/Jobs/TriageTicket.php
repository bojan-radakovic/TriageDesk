<?php

namespace App\Jobs;

use App\Enums\AiCallOutcome;
use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Models\AiCall;
use App\Models\Ticket;
use App\Triage\BudgetReservation;
use App\Triage\TriageCall;
use App\Triage\TriageResult;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\RateLimitedWithRedis;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

#[CountCrashesAsExceptions]
class TriageTicket implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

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
            if (! TriageCall::isPermanent($e)) {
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
        for ($i = 0; $i < TriageCall::MAX_ANSWERS; $i++) {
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
        $team = $this->ticket->team;
        $question = new TriageCall($this->ticket, $team->categories, config()->string('triage.model'), $previousErrors);

        $reservation = BudgetReservation::make($team, $question->maxCost);
        if ($reservation === null) {
            return NeedsHumanReason::BudgetExceeded;
        }

        // Stored before the call, so a call during which the worker dies leaves a trace too.
        $call = AiCall::create([
            'team_id' => $team->id, 'ticket_id' => $this->ticket->id, 'model' => $question->model, 'outcome' => AiCallOutcome::Started,
        ]);

        try {
            $answer = $question->send();
        } catch (Throwable $e) {
            $call->update(['outcome' => AiCallOutcome::Failed]);
            if (TriageCall::wasTurnedAway($e)) {
                $reservation->settle(0);
            }

            throw $e;
        }

        $reservation->settle($answer->costNanoUsd);
        $call->update([
            'outcome' => $answer->outcome,
            'input_tokens' => $answer->inputTokens,
            'output_tokens' => $answer->outputTokens,
            'cost_nano_usd' => $answer->costNanoUsd,
        ]);

        return $answer->result;
    }

    private function store(TriageResult $result): void
    {
        $unsure = $result->confidence < $this->ticket->team->confidence_threshold;

        $this->ticket->finishTriage([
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
        $this->ticket->finishTriage(['status' => TicketStatus::NeedsHuman, 'needs_human_reason' => $reason]);
    }
}
