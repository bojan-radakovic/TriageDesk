<?php

return [
    'model' => env('TRIAGE_MODEL', 'claude-haiku-5-5'),

    // How much the model thinks before it answers. Thinking is billed as output.
    'effort' => env('TRIAGE_EFFORT', 'low'),

    // Nano-dollars per token, which is the price in dollars per million tokens times 1000.
    // A model without a price is not called. Source: https://platform.claude.com/docs/en/about-claude/pricing
    'prices' => [
        'claude-haiku-5-5' => ['input' => 100, 'output' => 500],
        'claude-sonnet-5-6' => ['input' => 2_000, 'output' => 10_000],
    ],
];
