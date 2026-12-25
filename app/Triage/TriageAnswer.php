<?php

namespace App\Triage;

use App\Enums\AiCallOutcome;

final readonly class TriageAnswer
{
    /** @param TriageResult|list<string> $result The result, or what is wrong with the answer */
    public function __construct(
        public AiCallOutcome $outcome,
        public TriageResult|array $result,
        public int $inputTokens,
        public int $outputTokens,
        public int $costNanoUsd,
    ) {}
}
