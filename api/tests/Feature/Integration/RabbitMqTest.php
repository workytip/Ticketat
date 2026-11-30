<?php

use App\Services\Integration\Buses\RabbitMqBus;
use App\Services\Integration\PermanentEventFailure;
use App\Services\Integration\RabbitMq\AmqpConnector;
use App\Services\Integration\RabbitMq\Topology;
use App\Services\Integration\Subscribers\RabbitMqSubscriber;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * The RabbitMQ adapters against a real RabbitMQ (CI runs one; skipped when none is
 * reachable): publisher confirms, routing by event type, retries through the retry queue,
 * dead letters, and nothing lost when no queue is bound yet.
 */
beforeEach(function () {
    $this->connector = new AmqpConnector(config('integration.rabbitmq.url'));
    try {
        $this->admin = $this->connector->channel();
    } catch (Throwable) {
        $this->markTestSkipped('RabbitMQ is not running.');
    }
    $suffix = bin2hex(random_bytes(4));
    $this->exchange = "test.events.{$suffix}";
    $this->queue = "test.api.{$suffix}";
    $this->bus = new RabbitMqBus(new AmqpConnector(config('integration.rabbitmq.url')), $this->exchange);
    $this->publish = fn (string $name, int $version = 1, string $type = 'attendee.checked_in') => $this->bus->publish(['id' => $name, 'type' => $type, 'version' => $version, 'sequence' => 1, 'occurredAt' => 'now', 'payload' => ['name' => $name]]);
    // The queue exists before anything is published, as when the consumer has run once
    Topology::queue($this->admin, $this->exchange, $this->queue, ['attendee.*'], 200);
});

afterEach(function () {
    if (isset($this->admin)) {
        foreach (['', '.retry', '.dead'] as $suffix) {
            $this->admin->queue_delete($this->queue.$suffix);
        }
        $this->admin->exchange_delete($this->exchange);
        $this->connector->disconnect();
    }
});

/**
 * Runs the subscriber until $until returns true (or five seconds pass).
 */
function consumeRabbit(callable $handle, callable $until, int $maxDeliveries = 3): void
{
    $subscriber = new RabbitMqSubscriber(new AmqpConnector(config('integration.rabbitmq.url')), test()->exchange, test()->queue, ['attendee.*'], 200, $maxDeliveries, waitSeconds: 0.1);
    $started = microtime(true);
    $subscriber->subscribe($handle, fn () => $until() || microtime(true) - $started > 5);
}

/**
 * Messages waiting in a queue, removed from it.
 *
 * @return list<AMQPMessage>
 */
function drain(string $queue): array
{
    $messages = [];
    while ($message = test()->admin->basic_get($queue, true)) {
        $messages[] = $message;
    }

    return $messages;
}

it('delivers published events in order, routed by type, and acknowledges them', function () {
    ($this->publish)('First');
    ($this->publish)('Second');
    $seen = [];

    consumeRabbit(function (array $envelope) use (&$seen) {
        $seen[] = $envelope['payload']['name'];
    }, function () use (&$seen) {
        return count($seen) === 2;
    });

    expect($seen)->toBe(['First', 'Second'])
        ->and($this->admin->queue_declare($this->queue, true)[1])->toBe(0); // nothing left
});

it('keeps events no queue is bound for in ticketat.unrouted instead of dropping them', function () {
    drain(Topology::UNROUTED);

    ($this->publish)('Nobody listens', type: 'registration.changed');

    $kept = drain(Topology::UNROUTED);
    expect($kept)->toHaveCount(1)
        ->and(json_decode($kept[0]->getBody(), true)['id'])->toBe('Nobody listens')
        ->and($kept[0]->getRoutingKey())->toBe('registration.changed');
});

it('delivers a failed event again after the retry delay, then dead-letters it after the last attempt', function () {
    ($this->publish)('Flaky');
    $attempts = 0;
    $dead = [];

    consumeRabbit(function () use (&$attempts) {
        $attempts++;
        throw new RuntimeException('Database is down');
    }, function () use (&$dead) {
        $dead = [...$dead, ...drain("{$this->queue}.dead")];

        return $dead !== [];
    });

    $headers = $dead[0]->get('application_headers')->getNativeData();
    expect($attempts)->toBe(3)
        ->and($headers['x-reason'])->toBe('failed 3 times: Database is down')
        ->and($headers['x-original-queue'])->toBe($this->queue)
        ->and(json_decode($dead[0]->getBody(), true)['id'])->toBe('Flaky');
});

it('recovers when a retried event succeeds', function () {
    ($this->publish)('Second time lucky');
    $attempts = 0;

    consumeRabbit(function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new RuntimeException('Deadlock');
        }
    }, function () use (&$attempts) {
        return $attempts === 2;
    });

    expect($attempts)->toBe(2)
        ->and(drain("{$this->queue}.dead"))->toBe([]);
});

it('dead-letters permanent failures at once, and the events behind them still arrive', function () {
    ($this->publish)('From the future', 2);
    // Another connection: RabbitMQ keeps order per connection only, so it may arrive after "Fine"
    $this->admin->basic_publish(new AMQPMessage('not json'), $this->exchange, 'attendee.checked_in');
    ($this->publish)('Fine');
    $seen = [];

    consumeRabbit(function (array $envelope) use (&$seen) {
        if ($envelope['version'] !== 1) {
            throw new PermanentEventFailure('version 2 is not supported');
        }
        $seen[] = $envelope['payload']['name'];
    }, function () use (&$seen) {
        return $seen !== [] && $this->admin->queue_declare("{$this->queue}.dead", true)[1] === 2;
    });

    $reasons = array_map(fn ($m) => $m->get('application_headers')->getNativeData()['x-reason'], drain("{$this->queue}.dead"));
    expect($seen)->toBe(['Fine'])
        ->and($reasons)->toEqualCanonicalizing(['version 2 is not supported', 'Syntax error']);
});

it('says when RabbitMQ cannot be reached, so the relay keeps the event', function () {
    $bus = new RabbitMqBus(new AmqpConnector('amqp://guest:guest@127.0.0.1:1/%2f'), $this->exchange);

    expect(fn () => $bus->publish(['id' => 'x', 'type' => 't', 'version' => 1, 'sequence' => 1, 'occurredAt' => 'now', 'payload' => []]))
        ->toThrow(RuntimeException::class, 'RabbitMQ did not confirm event x');
});
