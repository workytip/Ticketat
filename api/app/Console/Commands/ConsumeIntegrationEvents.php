<?php

namespace App\Console\Commands;

use App\Services\Integration\EventSubscriber;
use App\Services\Integration\Inbox;
use Illuminate\Console\Command;

/**
 * Receives integration events from other services (today: check-ins from the Go service)
 * and hands them to the Inbox. Runs all the time, like `outbox:relay` (ADR 0006).
 */
final class ConsumeIntegrationEvents extends Command
{
    protected $signature = 'integration:consume';

    protected $description = 'Receive integration events from other services (check-ins)';

    private bool $stopping = false;

    public function handle(EventSubscriber $subscriber, Inbox $inbox): int
    {
        // Finish the event in hand on docker stop / deploys; unacknowledged ones come back
        $this->trap([SIGTERM, SIGINT], fn () => $this->stopping = true);

        $this->components->info('Consuming '.config('integration.consume.stream').' as '.config('integration.consume.group').'/'.config('integration.consume.consumer'));
        $subscriber->subscribe($inbox->handle(...), fn (): bool => $this->stopping);

        return self::SUCCESS;
    }
}
