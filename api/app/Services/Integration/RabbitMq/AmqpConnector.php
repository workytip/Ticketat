<?php

namespace App\Services\Integration\RabbitMq;

use InvalidArgumentException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use Throwable;

/**
 * Opens the connection to RabbitMQ (ADR 0008).
 *
 * Two words to know first:
 *
 * - **Connection:** one TCP connection to the broker. Opening one is slow (TCP, login,
 *   TLS for amqps), so a process keeps it open and reuses it.
 * - **Channel:** a light "virtual connection" inside it. All work (declaring queues,
 *   publishing, consuming) happens on a channel. A process can open many channels on one
 *   connection, e.g. one to consume and another to publish dead letters.
 *
 * The address comes as one URL (AMQP_URL), the format every RabbitMQ host gives:
 *
 *   amqp://user:password@host:5672/vhost     plain connection (local, docker-compose)
 *   amqps://user:password@host/vhost         TLS, port 5671 (CloudAMQP)
 *
 * A **vhost** (virtual host) is a separate space inside one RabbitMQ, with its own
 * exchanges, queues and users, like a database inside a database server. The default
 * one is called "/", which in a URL is written %2f (or left out).
 *
 * Connecting is lazy: nothing happens until the first channel() call, so a process
 * configured for Redis never opens a RabbitMQ connection. After disconnect(), the next
 * channel() connects again; that is how the relay and the consumer survive a broker
 * restart.
 */
final class AmqpConnector
{
    private ?AbstractConnection $connection = null;

    public function __construct(private readonly string $url) {}

    /**
     * A new channel on the (possibly new) connection.
     */
    public function channel(): AMQPChannel
    {
        $this->connection ??= AMQPConnectionFactory::create($this->config());

        return $this->connection->channel();
    }

    /**
     * Closes the connection, and with it every channel. Called after an error, so the
     * next channel() starts from a fresh connection instead of a broken one.
     */
    public function disconnect(): void
    {
        try {
            $this->connection?->close();
        } catch (Throwable) {
            // The connection is already broken (that is usually why we are here)
        }
        $this->connection = null;
    }

    /**
     * Turns the URL into php-amqplib's connection settings.
     */
    private function config(): AMQPConnectionConfig
    {
        $parts = parse_url($this->url);
        if ($parts === false || ! in_array($parts['scheme'] ?? '', ['amqp', 'amqps'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException('AMQP_URL must look like amqp://user:password@host:5672/vhost');
        }
        $secure = $parts['scheme'] === 'amqps';

        $config = new AMQPConnectionConfig;
        $config->setHost($parts['host']);
        $config->setPort($parts['port'] ?? ($secure ? 5671 : 5672));
        // Passwords may contain URL-encoded characters (%40 for @)
        $config->setUser(rawurldecode($parts['user'] ?? 'guest'));
        $config->setPassword(rawurldecode($parts['pass'] ?? 'guest'));
        $vhost = rawurldecode(ltrim($parts['path'] ?? '', '/'));
        $config->setVhost($vhost === '' ? '/' : $vhost);
        $config->setIsSecure($secure);
        $config->setConnectionTimeout(5);
        $config->setReadTimeout(10);
        $config->setWriteTimeout(10);
        // Heartbeat: client and broker send each other a small frame every 30 seconds. If
        // the other side stops answering, the connection is known to be dead (instead of
        // waiting forever on a cable that was pulled), and proxies and load balancers do
        // not close it for being idle.
        $config->setHeartbeat(30);

        return $config;
    }
}
