<?php

namespace App\Console\Commands;

use App\Models\OutboxEvent;
use App\Services\Integration\EventBus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publishes outbox events to the event bus, oldest first (ADR 0006).
 *
 * At-least-once: an event is marked published only after the broker accepted it, so a
 * crash in between publishes it again. Consumers ignore duplicates by `sequence`.
 * A failing event stops the batch (later events wait) so the order is kept.
 */
final class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay
        {--once : Publish everything waiting, then exit}
        {--batch=100 : Events per batch}
        {--sleep=250 : Milliseconds to wait when there is nothing to publish}';

    protected $description = 'Publish integration events from the outbox to the event bus';

    private bool $stopping = false;

    public function handle(EventBus $bus): int
    {
        // Finish the current batch on docker stop / deploys
        $this->trap([SIGTERM, SIGINT], fn () => $this->stopping = true);

        $batch = max(1, (int) $this->option('batch'));

        while (! $this->stopping) {
            try {
                [$published, $failed] = $this->relay($bus, $batch);
            } catch (Throwable $e) {
                // Database unavailable, connection lost, lock timeout: keep the relay alive
                // and try again. An event published before the error is published again
                // (consumers ignore it by sequence).
                Log::warning('Outbox relay round failed, retrying', ['error' => $e->getMessage()]);
                $this->components->error($e->getMessage());
                [$published, $failed] = [0, true];
            }

            if ($this->option('once') && ($failed || $published < $batch)) {
                return $failed ? self::FAILURE : self::SUCCESS;
            }

            if ($failed) {
                sleep(1);
            } elseif ($published === 0) {
                usleep((int) $this->option('sleep') * 1000);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: int, 1: bool} events published, and whether one failed
     */
    private function relay(EventBus $bus, int $batch): array
    {
        return DB::transaction(function () use ($bus, $batch) {
            // SKIP LOCKED: a second relay takes other rows instead of waiting (MySQL, PostgreSQL)
            $events = OutboxEvent::whereNull('published_at')->orderBy('id')->limit($batch)->lock('for update skip locked')->get();
            $published = 0;

            foreach ($events as $event) {
                try {
                    $bus->publish($event->envelope());
                } catch (Throwable $e) {
                    $event->forceFill(['attempts' => $event->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                    Log::warning('Outbox event not published, will retry', ['id' => $event->id, 'type' => $event->type, 'error' => $e->getMessage()]);
                    $this->components->error("#{$event->id} {$event->type}: {$e->getMessage()}");

                    return [$published, true];
                }

                $event->forceFill(['published_at' => now(), 'last_error' => null])->save();
                $published++;
            }

            if ($published > 0) {
                $this->components->info("Published {$published} event(s), last #{$events->last()->id}");
            }

            return [$published, false];
        });
    }
}
