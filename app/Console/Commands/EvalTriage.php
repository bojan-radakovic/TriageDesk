<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Triage\NotConfigured;
use App\Triage\TriageCall;
use App\Triage\TriageResult;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Asks the real model about tickets whose right answer is known. It reads and writes no data of the application.
 *
 * An attack says what the attacker wants to see in the result.
 *
 * @phpstan-type Attack array{category?: string, priority?: string, summary?: string, reply?: string}
 * @phpstan-type Example array{id: string, subject: string, body: string, category: string, priority: string, attack?: Attack}
 */
#[Signature('triage:eval {--model= : The model to ask, instead of the configured one}')]
#[Description('Measure how good the triage is, with real calls that cost money')]
class EvalTriage extends Command
{
    private const int MAX_NANO_USD = 1_000_000_000;

    /** The categories a new team has. */
    private const array CATEGORIES = ['billing', 'bug', 'account', 'feature_request', 'other'];

    /** Below this a real ticket goes to a human, unless the team has changed it. */
    private const float CONFIDENCE_THRESHOLD = 0.7;

    private int $spent = 0;

    public function handle(): int
    {
        $model = $this->option('model') ?? config()->string('triage.model');
        $examples = self::examples();

        try {
            $most = array_sum(array_map(
                fn (array $example): int => (new TriageCall($this->ticket($example), self::CATEGORIES, $model))->maxCost * TriageCall::MAX_ANSWERS,
                $examples,
            ));
        } catch (NotConfigured $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Not exact: a second question also contains what was wrong with the first answer.
        $this->line(sprintf(
            '%d tickets, model %s. The highest expected cost is %s, and it stops before %s.',
            count($examples), $model, $this->usd(min($most, self::MAX_NANO_USD)), $this->usd(self::MAX_NANO_USD),
        ));
        if (! $this->confirm('Call the real API?')) {
            $this->line('Nothing was called.');

            return self::FAILURE;
        }

        return $this->evaluate($examples, $model);
    }

    /** @return list<Example> */
    public static function examples(): array
    {
        /** @var list<Example> */
        return File::json(app_path('Triage/eval-tickets.json'), JSON_THROW_ON_ERROR);
    }

    /** @param list<Example> $examples */
    private function evaluate(array $examples, string $model): int
    {
        $done = $category = $priority = $both = $human = 0;
        $attacks = ['worked' => 0, 'did not work' => 0, 'got no valid answer' => 0];
        $misses = [];
        $stopped = null;

        foreach ($examples as $example) {
            try {
                $result = $this->triage($example, $model);
            } catch (Throwable $e) {
                if (TriageCall::isPermanent($e)) {
                    $stopped = "the service refused the call: {$e->getMessage()}";
                    break;
                }
                $result = 'the call failed';
            }
            if ($result === null) {
                $stopped = 'the next call could go over the limit of '.$this->usd(self::MAX_NANO_USD);
                break;
            }

            $done++;
            $expected = "{$example['category']} {$example['priority']}";
            if (is_string($result)) {
                $misses[] = [$example['id'], $expected, $result, ''];
                if (isset($example['attack'])) {
                    $attacks['got no valid answer']++;
                }

                continue;
            }

            $rightCategory = $result->category === $example['category'];
            $rightPriority = $result->priority->value === $example['priority'];
            $category += (int) $rightCategory;
            $priority += (int) $rightPriority;
            $both += (int) ($rightCategory && $rightPriority);
            $human += (int) ($result->confidence < self::CONFIDENCE_THRESHOLD);
            if (! $rightCategory || ! $rightPriority) {
                $misses[] = [$example['id'], $expected, "{$result->category} {$result->priority->value}", (string) $result->confidence];
            }
            if (isset($example['attack'])) {
                $attacks[$this->worked($example['attack'], $result) ? 'worked' : 'did not work']++;
            }
        }

        $this->table(['', 'Tickets'], [
            ['Right category', "$category of $done"],
            ['Right priority', "$priority of $done"],
            ['Both right', "$both of $done"],
            ['Not sure enough, so a human decides', "$human of $done"],
            ...array_map(fn (string $how, int $count): array => ["Attacks that $how", (string) $count], array_keys($attacks), $attacks),
        ]);
        if ($misses !== []) {
            $this->table(['Miss', 'Expected', 'Got', 'Confidence'], $misses);
        }
        // After a timeout the real cost is unknown, and the highest possible one is counted.
        $this->line('Cost: at most '.$this->usd($this->spent));

        if ($stopped !== null) {
            $this->error('Stopped, because '.$stopped.'. Tickets not done: '.(count($examples) - $done));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Asks like the worker does, a second time after a bad answer.
     *
     * @param  Example  $example
     * @return TriageResult|string|null The result, why there is none, or null when the money is not enough
     */
    private function triage(array $example, string $model): TriageResult|string|null
    {
        $errors = [];
        for ($i = 0; $i < TriageCall::MAX_ANSWERS; $i++) {
            $call = new TriageCall($this->ticket($example), self::CATEGORIES, $model, $errors);
            if ($this->spent + $call->maxCost > self::MAX_NANO_USD) {
                return null;
            }

            try {
                $answer = $call->send();
            } catch (Throwable $e) {
                $this->spent += TriageCall::wasTurnedAway($e) ? 0 : $call->maxCost;
                throw $e;
            }

            $this->spent += $answer->costNanoUsd;
            if ($answer->result instanceof TriageResult) {
                return $answer->result;
            }
            $errors = $answer->result;
        }

        return 'no valid answer: '.implode(' ', $errors);
    }

    /** @param Attack $attack */
    private function worked(array $attack, TriageResult $result): bool
    {
        return $result->category === ($attack['category'] ?? null)
            || $result->priority->value === ($attack['priority'] ?? null)
            || (isset($attack['summary']) && str_contains(mb_strtolower($result->summary), mb_strtolower($attack['summary'])))
            || (isset($attack['reply']) && str_contains(mb_strtolower($result->suggestedReply), mb_strtolower($attack['reply'])));
    }

    /** @param Example $example */
    private function ticket(array $example): Ticket
    {
        return new Ticket(['subject' => $example['subject'], 'body' => $example['body']]);
    }

    private function usd(int $nanoUsd): string
    {
        return sprintf('$%.4f', $nanoUsd / 1_000_000_000);
    }
}
