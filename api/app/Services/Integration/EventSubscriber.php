<?php

namespace App\Services\Integration;

/**
 * Receives integration events from other services (ADR 0006): the port. Redis Streams is
 * one adapter; RabbitMQ would be another, with the handlers unchanged.
 *
 * Delivery is at least once: a handler may see the same event twice and must not mind.
 */
interface EventSubscriber
{
    /**
     * Delivers events to $handle until $shouldStop returns true. An event is acknowledged
     * when $handle returns; it is delivered again later when $handle throws, or sent to the
     * dead letters when it throws PermanentEventFailure.
     *
     * @param  callable(array<string, mixed>): void  $handle  receives the envelope
     * @param  callable(): bool  $shouldStop
     */
    public function subscribe(callable $handle, callable $shouldStop): void;
}
