<?php

namespace App\Jobs;

use App\Enums\AiCallOutcome;
use App\Enums\NeedsHumanReason;
use App\Enums\TicketStatus;
use App\Models\AiCall;
use App\Models\Ticket;
use App\Triage\TriageAgent;
use App\Triage\TriageResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\Data\FinishReason;
use RuntimeException;
use Throwable;

class TriageTicket implements ShouldQueue
{
    use Queueable;

    private const int MAX_ANSWERS = 2;

    public int $tries = 1;

    /**
     * Longer than two calls, each of which may wait 10 seconds and be sent again by the SDK: 2 * (30 + 10 + 30).
     * The queue gives a job to another worker after 180 seconds (REDIS_QUEUE_RETRY_AFTER).
     */
    public int $timeout = 150;

    public bool $failOnTimeout = true;

    public function __construct(private readonly Ticket $ticket) {}

    public function handle(): void
    {
        if ($this->ticket->status !== TicketStatus::New) {
            return;
        }

        $errors = [];
        for ($i = 0; $i < self::MAX_ANSWERS; $i++) {
            $result = $this->ask($errors);

            if ($result instanceof TriageResult) {
                $this->store($result);

                return;
            }

            $errors = $result;
        }

        $this->leaveToHuman(NeedsHumanReason::InvalidAnswer);
    }

    public function failed(?Throwable $e): void
    {
        $this->leaveToHuman(NeedsHumanReason::AiUnavailable);
    }

    /**
     * @param  list<string>  $previousErrors
     * @return TriageResult|list<string> The result, or what is wrong with the answer
     */
    private function ask(array $previousErrors): TriageResult|array
    {
        $model = config()->string('triage.model');
        $price = config()->array('triage.prices')[$model] ?? null;
        if (! is_array($price) || ! is_int($price['input'] ?? null) || ! is_int($price['output'] ?? null)) {
            throw new RuntimeException("No price is set for the model $model.");
        }
        if (blank(config('ai.providers.anthropic.key'))) {
            throw new RuntimeException('ANTHROPIC_API_KEY is not set.');
        }

        $categories = $this->ticket->team->categories;
        $call = new AiCall(['team_id' => $this->ticket->team_id, 'ticket_id' => $this->ticket->id, 'model' => $model]);

        try {
            $response = (new TriageAgent($categories))
                ->prompt(TriageAgent::promptFor($this->ticket, $previousErrors), provider: 'anthropic', model: $model);
        } catch (Throwable $e) {
            $call->fill(['outcome' => AiCallOutcome::Failed])->save();

            throw $e;
        }

        $result = match ($response->steps->last()?->finishReason) {
            FinishReason::Stop => $this->check($response->toArray(), $categories),
            FinishReason::ContentFilter => AiCallOutcome::Refused,
            FinishReason::Length => AiCallOutcome::CutOff,
            default => AiCallOutcome::Invalid,
        };

        $call->fill([
            'outcome' => match (true) {
                $result instanceof TriageResult => AiCallOutcome::Valid,
                $result instanceof AiCallOutcome => $result,
                default => AiCallOutcome::Invalid,
            },
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
            'cost_nano_usd' => $response->usage->inputTokens * $price['input'] + $response->usage->outputTokens * $price['output'],
        ])->save();

        return $result instanceof AiCallOutcome ? ['It was not complete.'] : $result;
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
