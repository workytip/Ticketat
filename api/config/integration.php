<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Integration events (ADR 0006)
    |--------------------------------------------------------------------------
    |
    | Events for other services (the Go check-in service) are written to the outbox
    | table and published by `php artisan outbox:relay`.
    |
    | bus: "redis" (Redis Streams) or "memory" (tests, no broker).
    |
    */

    'bus' => env('INTEGRATION_BUS', 'redis'),

    'redis' => [
        // A connection without the cache/queue key prefix: other services read this exact name
        'connection' => 'events',
        'stream' => env('INTEGRATION_STREAM', 'ticketat.events'),
        // Trimmed (approximately) to this many entries; consumers that fall further behind
        // can catch up with `php artisan outbox:snapshot`
        'max_length' => (int) env('INTEGRATION_STREAM_MAX_LENGTH', 100000),
    ],

    // Published outbox rows are deleted after this many days
    'keep_published_days' => (int) env('INTEGRATION_KEEP_DAYS', 7),

];
