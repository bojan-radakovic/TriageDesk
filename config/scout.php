<?php

return [
    'driver' => env('SCOUT_DRIVER', 'null'),
    'prefix' => env('SCOUT_PREFIX', ''),
    'queue' => ['connection' => null, 'queue' => 'background'],
    'after_commit' => true,

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST'),
        'key' => env('MEILISEARCH_KEY'),
        'index-settings' => [
            'tickets' => [
                'searchableAttributes' => ['subject', 'summary', 'body'],
                'filterableAttributes' => ['team_id'],
            ],
        ],
    ],
];
