<?php

return [
    // The dashboard has no login, so it is only for local use.
    'dashboard' => (bool) env('HORIZON_DASHBOARD', false),

    // No session: there is no database table for one.
    'middleware' => [],

    'defaults' => [
        'triage' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'simple',
            'maxProcesses' => (int) env('HORIZON_PROCESSES', 5),
            'maxTime' => 3600,
            // Longer than a job may run (TriageTicket), shorter than REDIS_QUEUE_RETRY_AFTER.
            'timeout' => 160,
        ],
        // Mail, live events and the search index, so that they do not wait behind the triage.
        'background' => [
            'connection' => 'redis',
            'queue' => ['background'],
            'balance' => 'simple',
            'maxProcesses' => 2,
            'maxTime' => 3600,
            'tries' => 3,
            'backoff' => [5, 30],
            'timeout' => 60,
        ],
    ],

    'environments' => ['*' => ['triage' => [], 'background' => []]],
];
