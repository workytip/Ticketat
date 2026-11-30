<?php

namespace App\Services\Integration\Buses;

use App\Services\Integration\EventBus;
use Illuminate\Redis\Connections\Connection;
use RuntimeException;

/**
 * Publishes to one Redis stream, in order. Consumers read it with consumer groups
 * (acknowledgements, redelivery). The stream is trimmed to about `maxLength` entries.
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
