<?php

namespace App\Services\Integration\Buses;

use App\Services\Integration\EventBus;
use App\Services\Integration\RabbitMq\AmqpConnector;
use App\Services\Integration\RabbitMq\Topology;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Throwable;

/**
 * The RabbitMQ adapter of EventBus (ADR 0008): how `php artisan outbox:relay` publishes
 * when INTEGRATION_BUS=rabbitmq. RedisStreamsBus does the same job for Redis; the relay
 * does not know which one it has (see AppServiceProvider).
 *
 * Each event goes to the topic exchange ("ticketat.events") with its type as the routing
 * key, so consumers bind their queue to the types they want (see Topology).
 *
 * **Publisher confirms**, the key to not losing events: by default basic_publish() just
 * writes to the socket and returns, so a message can be lost if the broker crashes right
 * then, and the relay would still mark it published. With confirm mode on the channel,
 * the broker answers every message with "ack" (stored safely, on disk for a persistent
 * message on a durable queue) or "nack" (could not store it). publish() waits for that
 * answer: it returns only after an ack, and throws otherwise, so the relay keeps the
 * outbox row and tries again later. Same guarantee as Redis, where XADD returning an id
 * means the entry is stored.
 */
final class RabbitMqBus implements EventBus
{
    /** Kept open between events: opening a channel for every event would be slow. */
    private ?AMQPChannel $channel = null;

    /** Set by the nack handler when the broker refuses a message. */
    private bool $refused = false;

    public function __construct(
        private readonly AmqpConnector $connector,
        private readonly string $exchange,
        private readonly float $confirmTimeout = 5,
    ) {}

    public function publish(array $envelope): void
    {
        try {
            $channel = $this->channel();
            $this->refused = false;
            $channel->basic_publish(new AMQPMessage(json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [
                'content_type' => 'application/json',
                // Written to disk: survives a broker restart (the default is memory only)
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                // Shown in the management UI, and useful to trace one event
                'message_id' => $envelope['id'],
                'type' => $envelope['type'],
            ]), $this->exchange, $envelope['type']);

            // Blocks until the broker confirmed this message (ack or nack), or the timeout
            $channel->wait_for_pending_acks($this->confirmTimeout);
        } catch (Throwable $e) {
            // Broken connection, broker down, or no answer in time. Forget the channel and
            // connection: the next event reconnects from scratch.
            $this->channel = null;
            $this->connector->disconnect();

            throw new RuntimeException("RabbitMQ did not confirm event {$envelope['id']}: {$e->getMessage()}", previous: $e);
        }

        if ($this->refused) {
            throw new RuntimeException("RabbitMQ refused event {$envelope['id']} on {$this->exchange}.");
        }
    }

    /**
     * The publishing channel, created on first use: declares the exchange (so publishing
     * works even if no consumer ever ran) and turns confirm mode on.
     */
    private function channel(): AMQPChannel
    {
        if ($this->channel === null) {
            $channel = $this->connector->channel();
            Topology::exchange($channel, $this->exchange);
            $channel->confirm_select();
            $channel->set_nack_handler(function (): void {
                $this->refused = true;
            });
            $this->channel = $channel;
        }

        return $this->channel;
    }
}
