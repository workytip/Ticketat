<?php

namespace App\Services\Integration;

/**
 * Where integration events go (ADR 0006). The rest of the API only knows this interface:
 * changing broker (Redis Streams today, RabbitMQ later) means writing another adapter.
 */
interface EventBus
{
    /**
     * Publish one envelope. Throws when the broker did not accept it, so the relay keeps
     * it and tries again (at-least-once delivery: consumers must ignore duplicates).
     *
     * @param  array{id: string, type: string, version: int, sequence: int, occurredAt: string, payload: array<string, mixed>}  $envelope
     */
    public function publish(array $envelope): void;
}
