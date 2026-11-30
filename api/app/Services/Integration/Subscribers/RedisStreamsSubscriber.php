<?php

namespace App\Services\Integration\Subscribers;

use App\Services\Integration\EventSubscriber;
use App\Services\Integration\PermanentEventFailure;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use JsonException;
use Redis;
use Throwable;

/**
 * Reads one Redis stream with a consumer group, like the Go service does:
 *
 * - new events with XREADGROUP, acknowledged (XACK) only after the handler succeeded;
 * - events left pending (a failed handler, a crashed consumer) are claimed again after
 *   `claimIdleMs`, by this consumer or another one of the group (XPENDING, XCLAIM);
 * - after `maxDeliveries` attempts, or on PermanentEventFailure, the event is copied to
 *   the dead letter stream with the reason and acknowledged, so it never blocks the rest.
 */
final class RedisStreamsSubscriber implements EventSubscriber
{
    /** When pending messages were last checked (microtime), so it happens every claimIdleMs / 2. */
    private float $lastRetry = 0;

    public function __construct(
        private readonly Connection $redis,
        private readonly string $stream,
        private readonly string $group,
        private readonly string $consumer,
        private readonly ?string $deadStream = null,
        private readonly int $maxDeliveries = 5,
        private readonly int $claimIdleMs = 30_000,
        private readonly int $blockMs = 2_000,
        private readonly int $batch = 100,
    ) {}

    public function subscribe(callable $handle, callable $shouldStop): void
    {
        $this->createGroup();

        while (! $shouldStop()) {
            if (microtime(true) - $this->lastRetry >= $this->claimIdleMs / 2000) {
                $this->retryPending($handle);
                $this->lastRetry = microtime(true);
            }

            // XREADGROUP: up to $batch entries never given to anyone in this group (">"),
            // waiting up to $blockMs for new ones instead of polling in a tight loop. Each
            // entry read becomes "pending" for this consumer until it is acknowledged.
            $read = $this->client()->xReadGroup($this->group, $this->consumer, [$this->stream => '>'], $this->batch, $this->blockMs);

            foreach (is_array($read) ? ($read[$this->stream] ?? []) : [] as $id => $fields) {
                $this->process($handle, (string) $id, $fields);
            }
        }
    }

    /**
     * Messages read but not acknowledged for longer than claimIdleMs: their handler failed,
     * or the consumer that read them died. XPENDING lists them with how long they have been
     * idle and how many times they were delivered; XCLAIM takes one over for this consumer.
     */
    private function retryPending(callable $handle): void
    {
        $pending = $this->client()->xPending($this->stream, $this->group, '-', '+', $this->batch);

        // Each row: [id, consumer, idle ms, delivery count] (the consumer is not needed)
        foreach (is_array($pending) ? $pending : [] as [$id, , $idleMs, $deliveries]) {
            if ($idleMs < $this->claimIdleMs) {
                continue;
            }

            if ($deliveries >= $this->maxDeliveries) {
                $fields = $this->client()->xRange($this->stream, $id, $id)[$id] ?? [];
                $this->deadLetter($id, $fields, "failed {$deliveries} times");

                continue;
            }

            // Another consumer may claim it first: then it is not returned here
            foreach ($this->client()->xClaim($this->stream, $this->group, $this->consumer, $this->claimIdleMs, [$id]) ?: [] as $claimedId => $fields) {
                $this->process($handle, (string) $claimedId, $fields);
            }
        }
    }

    /**
     * One entry: run the handler, then acknowledge (done), dead-letter (never going to
     * work) or leave it pending (try again later).
     *
     * @param  array<string, string>  $fields  the entry's fields; "envelope" is the JSON
     */
    private function process(callable $handle, string $id, array $fields): void
    {
        try {
            $envelope = json_decode($fields['envelope'] ?? '', true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($envelope) || ! isset($envelope['type'], $envelope['version'], $envelope['payload'])) {
                throw new PermanentEventFailure('not an envelope');
            }

            $handle($envelope);
        } catch (JsonException|PermanentEventFailure $e) {
            $this->deadLetter($id, $fields, $e->getMessage());

            return;
        } catch (Throwable $e) {
            // Left pending: delivered again after claimIdleMs
            Log::warning('Integration event failed, will retry', ['stream' => $this->stream, 'id' => $id, 'error' => $e->getMessage()]);

            return;
        }

        // XACK: remove it from the pending list; it will not be delivered again
        $this->client()->xAck($this->stream, $this->group, [$id]);
    }

    /**
     * Gives up on an entry: copies it to the dead letter stream with the reason, then
     * acknowledges it. Read them with: redis-cli XRANGE ticketat.checkin.events.dead - +
     *
     * @param  array<string, string>  $fields
     */
    private function deadLetter(string $id, array $fields, string $reason): void
    {
        $this->client()->xAdd($this->deadStream ?? "{$this->stream}.dead", '*', [
            'stream' => $this->stream,
            'originalId' => $id,
            'group' => $this->group,
            'reason' => $reason,
            'envelope' => $fields['envelope'] ?? '',
        ]);
        $this->client()->xAck($this->stream, $this->group, [$id]);
        Log::error('Integration event dead-lettered', ['stream' => $this->stream, 'id' => $id, 'reason' => $reason]);
    }

    /**
     * From the start of the stream ("0"), so events published before the first run are
     * read too. Already existing (BUSYGROUP) is fine.
     */
    private function createGroup(): void
    {
        // The last argument (MKSTREAM) creates the stream too if nobody published yet.
        // phpredis returns false (it does not throw) when the group exists; clear that error
        $this->client()->xGroup('CREATE', $this->stream, $this->group, '0', true);
        $this->client()->clearLastError();
    }

    private function client(): Redis
    {
        return $this->redis->client();
    }
}
