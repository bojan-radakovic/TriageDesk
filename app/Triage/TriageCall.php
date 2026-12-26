<?php

namespace App\Triage;

use App\Enums\AiCallOutcome;
use App\Models\Ticket;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\Data\FinishReason;
use Throwable;

/** One question to the model about one ticket. The worker and triage:eval both use it, so the eval measures the real thing. */
final readonly class TriageCall
{
    /** A bad answer is asked for once more, with the errors. */
    public const int MAX_ANSWERS = 2;

    /** The highest possible cost. */
    public int $maxCost;

    private TriageAgent $agent;

    private string $prompt;

    private int $inputPrice;

    private int $outputPrice;

    /**
     * @param  list<string>  $categories
     * @param  list<string>  $previousErrors
     *
     * @throws NotConfigured
     */
    public function __construct(Ticket $ticket, private array $categories, public string $model, array $previousErrors = [])
    {
        $price = config()->array('triage.prices')[$model] ?? null;
        if (! is_array($price) || ! is_int($price['input'] ?? null) || ! is_int($price['output'] ?? null)) {
            throw new NotConfigured("No price is set for the model $model.");
        }
        if (blank(config('ai.providers.anthropic.key'))) {
            throw new NotConfigured('ANTHROPIC_API_KEY is not set.');
        }

        $this->inputPrice = $price['input'];
        $this->outputPrice = $price['output'];
        $this->agent = new TriageAgent($categories);
        $this->prompt = TriageAgent::promptFor($ticket, $previousErrors);
        $this->maxCost = $this->cost($this->agent->maxInputTokens($this->prompt), TriageAgent::MAX_OUTPUT_TOKENS);
    }

    public function send(): TriageAnswer
    {
        $response = $this->agent->prompt($this->prompt, provider: 'anthropic', model: $this->model, timeout: config()->integer('triage.timeout'));

        $result = match ($response->steps->last()?->finishReason) {
            FinishReason::Stop => $this->check($response->toArray()),
            FinishReason::ContentFilter => AiCallOutcome::Refused,
            FinishReason::Length => AiCallOutcome::CutOff,
            default => AiCallOutcome::Invalid,
        };

        return new TriageAnswer(
            match (true) {
                $result instanceof TriageResult => AiCallOutcome::Valid,
                $result instanceof AiCallOutcome => $result,
                default => AiCallOutcome::Invalid,
            },
            $result instanceof AiCallOutcome ? ['It was not complete.'] : $result,
            $response->usage->inputTokens,
            $response->usage->outputTokens,
            $this->cost($response->usage->inputTokens, $response->usage->outputTokens),
        );
    }

    /** Whether trying again would only bring the same error. */
    public static function isPermanent(Throwable $e): bool
    {
        $status = self::statusOf($e);

        return $e instanceof NotConfigured
            || ($status !== null && $status < 500 && ! in_array($status, [408, 409, 429], true));
    }

    /** Whether the service answered without starting to work, so nothing is billed. After a timeout that is not known. */
    public static function wasTurnedAway(Throwable $e): bool
    {
        $status = self::statusOf($e);

        return $status !== null && ($status < 500 || $status === 529);
    }

    private static function statusOf(Throwable $e): ?int
    {
        $http = $e instanceof RequestException ? $e : $e->getPrevious();

        return $http instanceof RequestException ? $http->response->status() : null;
    }

    private function cost(int $inputTokens, int $outputTokens): int
    {
        return $inputTokens * $this->inputPrice + $outputTokens * $this->outputPrice;
    }

    /**
     * @param  array<mixed>  $answer
     * @return TriageResult|list<string>
     */
    private function check(array $answer): TriageResult|array
    {
        try {
            return TriageResult::fromAnswer($answer, $this->categories);
        } catch (ValidationException $e) {
            return array_values(array_filter(Arr::flatten($e->errors()), is_string(...)));
        }
    }
}
