<?php

namespace App\Services\Integration\Buses;

use App\Services\Integration\EventBus;

/**
 * Keeps published envelopes in memory: tests, and running without a broker.
 */
final class InMemoryBus implements EventBus
{
    /** @var list<array<string, mixed>> */
    public array $published = [];

    public function publish(array $envelope): void
    {
        $this->published[] = $envelope;
    }
}
