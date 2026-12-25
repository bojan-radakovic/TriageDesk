<?php

return [
    'model' => env('TRIAGE_MODEL', 'claude-haiku-5-5'),

    // How much the model thinks before it answers. Thinking is billed as output.
    'effort' => env('TRIAGE_EFFORT', 'low'),

    // Seconds one call may take.
    'timeout' => (int) env('TRIAGE_TIMEOUT', 30),

    // How many triages a team can start in a minute. The others wait.
    'per_minute' => (int) env('TRIAGE_PER_MINUTE', 30),

    // Seconds to wait after the first failure and after the next one.
    'backoff' => array_map(intval(...), explode(',', (string) env('TRIAGE_BACKOFF', '10,60'))),

    // Seconds after which a ticket that is still new is sent to the triage again.
    'recover_after' => (int) env('TRIAGE_RECOVER_AFTER', 120),

    // Nano-dollars per token, which is the price in dollars per million tokens times 1000.
    // A model without a price is not called. Source: https://platform.claude.com/docs/en/about-claude/pricing
    'prices' => [
        'claude-haiku-5-5' => ['input' => 100, 'output' => 500],
        'claude-sonnet-5-6' => ['input' => 2_000, 'output' => 10_000],
    ],
];
