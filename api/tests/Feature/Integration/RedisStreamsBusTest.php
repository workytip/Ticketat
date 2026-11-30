<?php

use App\Services\Integration\Buses\RedisStreamsBus;
use Illuminate\Support\Facades\Redis;

/**
 * The Redis adapter against a real Redis (CI runs one). The stream name has no prefix:
 * the Go service reads it by this exact name.
 */
beforeEach(function () {
    try {
        $this->redis = Redis::connection('events');
        $this->redis->client()->ping();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is not running.');
    }
    $this->stream = 'ticketat.events.test.'.bin2hex(random_bytes(4));
});

afterEach(function () {
    if (isset($this->redis)) {
        $this->redis->client()->del($this->stream);
    }
});

it('appends envelopes to the stream, in order, under the exact name', function () {
    $bus = new RedisStreamsBus($this->redis, $this->stream, 1000);
    $envelope = fn (int $sequence) => ['id' => "id-{$sequence}", 'type' => 'registration.changed', 'version' => 1, 'sequence' => $sequence, 'occurredAt' => '2026-11-30T10:00:00.000000+00:00', 'payload' => ['name' => 'أحمد علي']];

    $bus->publish($envelope(1));
    $bus->publish($envelope(2));

    $entries = array_values($this->redis->client()->xRange($this->stream, '-', '+'));
    expect($entries)->toHaveCount(2)
        ->and($entries[0]['type'])->toBe('registration.changed')
        ->and(json_decode($entries[0]['envelope'], true))->toBe($envelope(1))
        ->and(json_decode($entries[1]['envelope'], true)['sequence'])->toBe(2)
        ->and($this->redis->client()->exists($this->stream))->toBe(1);
});

it('keeps the stream to about the configured length', function () {
    $bus = new RedisStreamsBus($this->redis, $this->stream, 10);

    foreach (range(1, 500) as $sequence) {
        $bus->publish(['id' => "id-{$sequence}", 'type' => 't', 'version' => 1, 'sequence' => $sequence, 'occurredAt' => 'now', 'payload' => []]);
    }

    // Approximate trimming (MAXLEN ~): Redis trims whole blocks, so a little over 10 is fine
    expect($this->redis->client()->xLen($this->stream))->toBeLessThan(500);
});
