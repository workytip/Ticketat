<?php

namespace App\Services\Integration\Buses;

use App\Services\Integration\EventBus;
use Illuminate\Redis\Connections\Connection;
use RuntimeException;

/**
 * Publishes to one Redis stream, in order (the Redis adapter of EventBus, used by
 * `php artisan outbox:relay`). Consumers read it with consumer groups
 * (acknowledgements, redelivery). The stream is trimmed to about `maxLength` entries.
 *
 * A stream is an append-only log: XADD adds an entry at the end, with an id Redis makes
 * from the time ("1764470000000-0"), so entries stay in publishing order. Reading does
 * not remove them (unlike a queue), which is why a new consumer group can read the whole
 * history, and why the stream must be trimmed or it grows forever.
 */
final class RedisStreamsBus implements EventBus
{
    public function __construct(
        private readonly Connection $redis,
        private readonly string $stream,
        private readonly int $maxLength,
    ) {}

    public function publish(array $envelope): void
    {
        // xAdd(stream, '*' = let Redis choose the id, fields, max length, approximate).
        // Approximate trimming (MAXLEN ~) lets Redis drop whole internal blocks, which is
        // much cheaper than keeping exactly maxLength entries.
        $id = $this->redis->client()->xAdd(
            $this->stream,
            '*',
            ['type' => $envelope['type'], 'envelope' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            $this->maxLength,
            true,
        );

        if (! is_string($id) || $id === '') {
            throw new RuntimeException("Redis did not accept event {$envelope['id']} on {$this->stream}.");
        }
    }
}
