<?php

namespace App\Services\Integration\RabbitMq;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * The "topology": which exchanges and queues exist, and how they are connected (ADR 0008).
 *
 * How RabbitMQ moves a message, like a post office:
 *
 * - A producer never writes to a queue directly. It hands the message to an **exchange**
 *   (the sorting desk) with a **routing key** (the address). Here the routing key is the
 *   event type, e.g. "registration.changed".
 * - A **queue** is a mailbox that keeps messages until a consumer takes them. Each
 *   consuming service has its own queue ("checkin" for the Go service, "api" for the API).
 * - A **binding** is a rule "copy messages whose key matches this pattern into this
 *   queue". A **topic** exchange matches patterns by words separated by dots:
 *   "registration.*" matches "registration.changed"; "#" would match everything.
 *
 * So the producer does not know who listens. Adding a new consumer (e.g. an analytics
 * service) means a new queue bound to the same exchange: the producer does not change.
 * One message can match several bindings and is then copied to every queue (fan-out).
 *
 *   producer ──▶ exchange (topic, routing key = event type) ──binding──▶ {queue}  ──▶ consumer
 *                   │ no queue bound for that key                          │ failed (rejected)
 *                   ▼                                                      ▼
 *               ticketat.unrouted (nothing is silently dropped)      {queue}.retry ──after the TTL──▶ back to {queue}
 *                                                                    {queue}.dead (gave up, with the reason)
 *
 * Who declares what: declaring is idempotent ("create it if it does not exist yet"), so
 * every process declares what it uses when it starts, and the order in which services
 * start does not matter. The Go service declares the same things in
 * checkin/internal/events/rabbitmq/topology.go. The arguments must be exactly the same
 * on both sides: if a queue already exists with other arguments, RabbitMQ refuses the
 * declaration (PRECONDITION_FAILED) instead of silently changing it.
 *
 * Every exchange and queue here is **durable** (it survives a broker restart), and the
 * messages are persistent (written to disk), so a restart loses nothing.
 */
final class Topology
{
    /** Exchange and queue that keep messages no queue was bound for. */
    public const UNROUTED = 'ticketat.unrouted';

    /**
     * A producer's topic exchange.
     *
     * By default RabbitMQ **drops** a message that matches no binding, without any error:
     * if the API publishes before the Go service has ever started (so its queue does not
     * exist yet), the event would be lost. The "alternate-exchange" argument sends such
     * messages to ticketat.unrouted instead, where they can be seen and re-sent.
     */
    public static function exchange(AMQPChannel $channel, string $exchange): void
    {
        // The alternate exchange: "fanout" sends every message to every bound queue,
        // ignoring the routing key. One queue is bound, so everything lands there.
        // Arguments of exchange_declare: name, type, passive, durable, auto_delete
        $channel->exchange_declare(self::UNROUTED, 'fanout', false, true, false);
        // Arguments of queue_declare: name, passive, durable, exclusive, auto_delete, nowait, arguments
        $channel->queue_declare(self::UNROUTED, false, true, false, false, false, new AMQPTable(['x-queue-type' => 'quorum']));
        $channel->queue_bind(self::UNROUTED, self::UNROUTED);

        $channel->exchange_declare($exchange, 'topic', false, true, false, false, false, new AMQPTable(['alternate-exchange' => self::UNROUTED]));
    }

    /**
     * A consumer's queue, bound to the exchange for these routing keys, with its retry
     * and dead letter queues.
     *
     * **Quorum queues** ("x-queue-type": "quorum") are the type RabbitMQ recommends for
     * data that must not be lost: they are copied to several nodes of a cluster and agree
     * on every change (the Raft algorithm), so a node can die without losing messages.
     * With one node, as here, they behave like a normal durable queue.
     *
     * **Retrying later without writing a timer**, with two features of RabbitMQ:
     *
     * - A **dead letter exchange** (DLX): when a consumer rejects a message, or it expires,
     *   RabbitMQ re-publishes it to the DLX with a routing key, instead of deleting it.
     *   The DLX "" is the *default exchange*, which delivers to the queue whose name is the
     *   routing key. So "x-dead-letter-routing-key: api.retry" means "move it to api.retry".
     * - A **TTL** (time to live, "x-message-ttl"): a message older than this expires.
     *
     * Combined: {queue} rejects a message → it moves to {queue}.retry, which nobody
     * consumes → after the TTL it expires → {queue}.retry's own DLX moves it back to
     * {queue}, and the consumer gets it again. Each time, RabbitMQ adds an entry to the
     * message's "x-death" header, which the consumer reads to count attempts.
     *
     * {queue}.dead is a plain queue: the consumer copies a message there when it gives up
     * (see RabbitMqSubscriber::deadLetter). Nothing consumes it; a person looks at it.
     *
     * @param  list<string>  $bindings  routing key patterns, e.g. "attendee.*"
     */
    public static function queue(AMQPChannel $channel, string $exchange, string $queue, array $bindings, int $retryAfterMs): void
    {
        self::exchange($channel, $exchange);

        $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'quorum',
            // Rejected messages go to {queue}.retry
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => "{$queue}.retry",
        ]));
        $channel->queue_declare("{$queue}.retry", false, true, false, false, false, new AMQPTable([
            'x-queue-type' => 'quorum',
            // Expired messages go back to {queue}
            'x-message-ttl' => $retryAfterMs,
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $queue,
        ]));
        $channel->queue_declare("{$queue}.dead", false, true, false, false, false, new AMQPTable(['x-queue-type' => 'quorum']));

        // The bindings: which event types this queue receives
        foreach ($bindings as $key) {
            $channel->queue_bind($queue, $exchange, $key);
        }
    }
}
