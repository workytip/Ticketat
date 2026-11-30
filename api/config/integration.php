<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Integration events (ADR 0006)
    |--------------------------------------------------------------------------
    |
    | Events for other services (the Go check-in service) are written to the outbox
    | table and published by `php artisan outbox:relay`. Events from other services are
    | received by `php artisan integration:consume`.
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

    /*
    | Events the API receives (`php artisan integration:consume`): check-ins published by
    | the Go check-in service. Every API instance joins the same group, so each event is
    | handled once; the consumer name tells the instances apart.
    */
    'consume' => [
        'stream' => env('INTEGRATION_CONSUME_STREAM', 'ticketat.checkin.events'),
        'group' => env('INTEGRATION_CONSUME_GROUP', 'api'),
        'consumer' => env('INTEGRATION_CONSUMER', gethostname() ?: 'api'),
    ],

    // Published outbox rows are deleted after this many days
    'keep_published_days' => (int) env('INTEGRATION_KEEP_DAYS', 7),

];
