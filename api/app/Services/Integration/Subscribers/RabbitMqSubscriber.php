<?php

namespace App\Services\Integration\Subscribers;

use App\Services\Integration\EventSubscriber;
use App\Services\Integration\PermanentEventFailure;
use App\Services\Integration\RabbitMq\AmqpConnector;
use App\Services\Integration\RabbitMq\Topology;
use Illuminate\Support\Facades\Log;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * The RabbitMQ adapter of EventSubscriber (ADR 0008): how `php artisan integration:consume`
 * receives check-ins when INTEGRATION_BUS=rabbitmq. It gives the same guarantees as
 * RedisStreamsSubscriber, using RabbitMQ's own tools.
 *
 * The life of one message:
 *
 * 1. RabbitMQ **delivers** it to this consumer and marks it "unacknowledged": it stays in
 *    the queue, reserved for us, until we answer.
 * 2. We run the handler (Inbox → RecordCheckIn), then answer:
 *    - **ack** (success): RabbitMQ deletes it.
 *    - **nack without requeue** (failed, try later): RabbitMQ dead-letters it to
 *      {queue}.retry, and puts it back on the queue after the retry delay (see Topology).
 *    - **copy to {queue}.dead, then ack** (give up): after maxDeliveries attempts, or at
 *      once when it can never succeed (unreadable JSON, unknown version).
 * 3. If the process dies before answering, RabbitMQ notices the closed connection and
 *    delivers the message again (to us after a restart, or to another instance). So a
 *    message is processed **at least once**; Inbox's handlers ignore repeats.
 *
 * Why not "nack with requeue"? That puts the message straight back at the head of the
 * queue: a failing message would be retried hundreds of times a second while the
 * database is down. The retry queue adds a pause between attempts.
 */
final class RabbitMqSubscriber implements EventSubscriber
{
    /** The channel we consume on; null when disconnected. */
    private ?AMQPChannel $channel = null;

    /** A second channel, in confirm mode, to publish dead letters safely. */
    private ?AMQPChannel $deadLetters = null;

    /**
     * @param  string  $exchange  the producer's exchange, e.g. "ticketat.checkin.events"
     * @param  string  $queue  this service's queue, e.g. "api" (shared by every API instance:
     *                         RabbitMQ shares the messages out between them)
     * @param  list<string>  $bindings  event types to receive, e.g. ["attendee.*"]
     * @param  int  $prefetch  at most this many unacknowledged messages in hand at once
     *                         (basic.qos). Without a limit, RabbitMQ would push the whole
     *                         queue into this process's memory, and other instances would
     *                         get nothing.
     * @param  float  $waitSeconds  how long one wait for messages lasts before checking
     *                              whether to stop (SIGTERM on deploys)
     */
    public function __construct(
        private readonly AmqpConnector $connector,
        private readonly string $exchange,
        private readonly string $queue,
        private readonly array $bindings,
        private readonly int $retryAfterMs = 30_000,
        private readonly int $maxDeliveries = 5,
        private readonly int $prefetch = 50,
        private readonly float $waitSeconds = 1,
    ) {}

    public function subscribe(callable $handle, callable $shouldStop): void
    {
        while (! $shouldStop()) {
            try {
                // Connect and start consuming (again, after an error)
                $this->channel ??= $this->start($handle);
                // Reads from the socket; for each delivery it calls our callback (process).
                // Throws AMQPTimeoutException when nothing arrived within waitSeconds.
                $this->channel->wait(null, false, $this->waitSeconds);
            } catch (AMQPTimeoutException) {
                // Nothing arrived: loop to check $shouldStop, then wait again
            } catch (Throwable $e) {
                // Broker restarted, network lost. Messages we had not acknowledged go back
                // to the queue by themselves; we only need to reconnect.
                Log::warning('RabbitMQ consumer disconnected, reconnecting', ['queue' => $this->queue, 'error' => $e->getMessage()]);
                $this->reset();
                if (! $shouldStop()) {
                    sleep(1);
                }
            }
        }

        $this->reset();
    }

    /**
     * Declares the topology, then registers this process as a consumer of the queue.
     */
    private function start(callable $handle): AMQPChannel
    {
        $channel = $this->connector->channel();
        Topology::queue($channel, $this->exchange, $this->queue, $this->bindings, $this->retryAfterMs);
        // basic_qos(prefetch size in bytes (0 = no limit), prefetch count, per channel)
        $channel->basic_qos(0, $this->prefetch, false);
        // basic_consume(queue, consumer tag ('' = let RabbitMQ choose), no_local,
        // no_ack = false: we acknowledge ourselves, exclusive, nowait, callback)
        $channel->basic_consume($this->queue, '', false, false, false, false, fn (AMQPMessage $message) => $this->process($handle, $message));

        $this->deadLetters = $this->connector->channel();
        $this->deadLetters->confirm_select();

        return $channel;
    }

    /**
     * One delivery: run the handler and answer RabbitMQ (ack, retry later, or give up).
     */
    private function process(callable $handle, AMQPMessage $message): void
    {
        try {
            $envelope = json_decode($message->getBody(), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($envelope) || ! isset($envelope['type'], $envelope['version'], $envelope['payload'])) {
                throw new PermanentEventFailure('not an envelope');
            }

            $handle($envelope);
        } catch (JsonException|PermanentEventFailure $e) {
            // Retrying cannot fix it: give up now, and keep the reason
            $this->deadLetter($message, $e->getMessage());

            return;
        } catch (Throwable $e) {
            // Probably temporary (database down, deadlock): try again later
            $attempt = $this->failedAttempts($message) + 1;
            if ($attempt >= $this->maxDeliveries) {
                $this->deadLetter($message, "failed {$attempt} times: {$e->getMessage()}");

                return;
            }
            Log::warning('Integration event failed, will retry', ['queue' => $this->queue, 'attempt' => $attempt, 'error' => $e->getMessage()]);
            // nack(requeue: false): RabbitMQ sends it to the queue's dead letter route,
            // {queue}.retry, which sends it back here after the retry delay
            $message->nack(false);

            return;
        }

        $message->ack();
    }

    /**
     * How many times this message was rejected from our queue before.
     *
     * Every time RabbitMQ dead-letters a message, it updates the "x-death" header: a list
     * with one entry per (queue, reason), each with a count. For a message that failed
     * twice it looks like:
     *
     *   [{queue: "api", reason: "rejected", count: 2}, {queue: "api.retry", reason: "expired", count: 2}]
     *
     * We count only the entries of our queue (the "expired" ones are the waits in
     * {queue}.retry, not failures).
     */
    private function failedAttempts(AMQPMessage $message): int
    {
        if (! $message->has('application_headers')) {
            return 0;
        }
        /** @var AMQPTable $headers custom headers travel as an AMQP table */
        $headers = $message->get('application_headers');
        $deaths = $headers->getNativeData()['x-death'] ?? [];

        return (int) collect($deaths)->where('queue', $this->queue)->sum('count');
    }

    /**
     * Gives up on a message: copies it to {queue}.dead with the reason, then acknowledges
     * the original so it leaves the queue and stops blocking anything.
     *
     * The copy is published with confirms and acknowledged only after RabbitMQ stored it:
     * acknowledging first could lose the message if the copy failed.
     */
    private function deadLetter(AMQPMessage $message, string $reason): void
    {
        // The default exchange ('') delivers to the queue named by the routing key
        $this->deadLetters->basic_publish(new AMQPMessage($message->getBody(), [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            // Read them in the management UI (Queues → {queue}.dead → Get messages)
            'application_headers' => new AMQPTable(['x-reason' => mb_substr($reason, 0, 1000), 'x-original-queue' => $this->queue, 'x-original-routing-key' => $message->getRoutingKey()]),
        ]), '', "{$this->queue}.dead");
        $this->deadLetters->wait_for_pending_acks(5);
        $message->ack();
        Log::error('Integration event dead-lettered', ['queue' => $this->queue, 'reason' => $reason]);
    }

    /**
     * Forgets the channels and closes the connection (after an error, or when stopping).
     */
    private function reset(): void
    {
        $this->channel = null;
        $this->deadLetters = null;
        $this->connector->disconnect();
    }
}
