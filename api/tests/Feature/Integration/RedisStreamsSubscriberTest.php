<?php

use App\Services\Integration\Buses\RedisStreamsBus;
use App\Services\Integration\PermanentEventFailure;
use App\Services\Integration\Subscribers\RedisStreamsSubscriber;
use Illuminate\Support\Facades\Redis;

/**
 * The consumer adapter against a real Redis (CI runs one): acknowledgements, retries and
 * dead letters, as the Go service does them.
 */
beforeEach(function () {
    try {
        $this->redis = Redis::connection('events');
        $this->redis->client()->ping();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is not running.');
    }
    $this->stream = 'ticketat.checkin.events.test.'.bin2hex(random_bytes(4));
    $bus = new RedisStreamsBus($this->redis, $this->stream, 1000);
    $this->publish = fn (string $name, int $version = 1) => $bus->publish(['id' => $name, 'type' => 'attendee.checked_in', 'version' => $version, 'sequence' => 1, 'occurredAt' => 'now', 'payload' => ['name' => $name]]);
});

afterEach(function () {
    if (isset($this->redis)) {
        $this->redis->client()->del($this->stream, "{$this->stream}.dead");
    }
});

/**
 * Runs the subscriber until $until returns true (or two seconds pass).
 */
function consume(callable $handle, callable $until, int $claimIdleMs = 30_000): RedisStreamsSubscriber
{
    $subscriber = new RedisStreamsSubscriber(test()->redis, test()->stream, 'api', 'test', claimIdleMs: $claimIdleMs, blockMs: 50, maxDeliveries: 3);
    $started = microtime(true);
    $subscriber->subscribe($handle, fn () => $until() || microtime(true) - $started > 2);

    return $subscriber;
}

it('delivers events published before it started, in order, and acknowledges them', function () {
    ($this->publish)('First');
    ($this->publish)('Second');
    $seen = [];

    consume(function (array $envelope) use (&$seen) {
        $seen[] = $envelope['payload']['name'];
    }, function () use (&$seen) {
        return count($seen) === 2;
    });

    expect($seen)->toBe(['First', 'Second'])
        ->and($this->redis->client()->xPending($this->stream, 'api')[0])->toBe(0);
});

it('delivers a failed event again, then dead-letters it after the last attempt', function () {
    ($this->publish)('Flaky');
    $attempts = 0;
    $dead = fn () => $this->redis->client()->xLen("{$this->stream}.dead") === 1;

    consume(function () use (&$attempts) {
        $attempts++;
        throw new RuntimeException('Database is down');
    }, $dead, claimIdleMs: 100);

    $letter = array_values($this->redis->client()->xRange("{$this->stream}.dead", '-', '+'))[0];
    expect($attempts)->toBe(3)
        ->and($letter['reason'])->toBe('failed 3 times')
        ->and(json_decode($letter['envelope'], true)['id'])->toBe('Flaky')
        ->and($this->redis->client()->xPending($this->stream, 'api')[0])->toBe(0);
});

it('dead-letters permanent failures at once, and the events behind them still arrive', function () {
    ($this->publish)('From the future', 2);
    $this->redis->client()->xAdd($this->stream, '*', ['envelope' => 'not json']);
    ($this->publish)('Fine');
    $seen = [];

    consume(function (array $envelope) use (&$seen) {
        if ($envelope['version'] !== 1) {
            throw new PermanentEventFailure('version 2 is not supported');
        }
        $seen[] = $envelope['payload']['name'];
    }, function () use (&$seen) {
        return $seen !== [];
    });

    $reasons = array_column(array_values($this->redis->client()->xRange("{$this->stream}.dead", '-', '+')), 'reason');
    expect($seen)->toBe(['Fine'])
        ->and($reasons)->toBe(['version 2 is not supported', 'Syntax error']);
});
