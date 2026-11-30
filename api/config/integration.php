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
    | bus: "redis" (Redis Streams, the default), "rabbitmq" (ADR 0008) or "memory"
    | (tests, no broker). The Go check-in service must use the same broker (BROKER).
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

    'rabbitmq' => [
        // amqps://... for TLS (CloudAMQP). "%2f" is the default vhost "/"
        'url' => env('AMQP_URL', 'amqp://guest:guest@localhost:5672/%2f'),
        // The topic exchange the API publishes to (the same name as the Redis stream)
        'exchange' => env('INTEGRATION_STREAM', 'ticketat.events'),
        // A failed message waits this long in {queue}.retry before it is delivered again
        'retry_after_ms' => (int) env('INTEGRATION_RETRY_AFTER_MS', 30000),
        'prefetch' => 50,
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
        // RabbitMQ: the group is the queue's name, bound to the exchange for these types
        'bindings' => ['attendee.*'],
    ],

    // Published outbox rows are deleted after this many days
    'keep_published_days' => (int) env('INTEGRATION_KEEP_DAYS', 7),

];
