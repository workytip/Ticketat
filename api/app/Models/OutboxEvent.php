<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An integration event waiting to be (or already) published to other services.
 *
 * @property int $id publishing order, sent as "sequence"
 * @property string $event_id
 * @property string $type
 * @property int $version
 * @property array<string, mixed> $payload
 * @property Carbon $occurred_at
 * @property Carbon|null $published_at
 * @property int $attempts
 * @property string|null $last_error
 */
class OutboxEvent extends Model
{
    /**
     * MassPrunable: `php artisan model:prune` (scheduled daily in routes/console.php)
     * deletes the rows prunable() selects, in one DELETE query per chunk.
     */
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = ['event_id', 'type', 'version', 'payload', 'occurred_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    /**
     * Published events are kept a few days (to look into problems), then deleted.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::whereNotNull('published_at')->where('published_at', '<', now()->subDays(config('integration.keep_published_days')));
    }

    /**
     * The message other services receive. Broker-independent (ADR 0006): the same JSON
     * goes to Redis Streams today and could go to RabbitMQ tomorrow.
     *
     * @return array{id: string, type: string, version: int, sequence: int, occurredAt: string, payload: array<string, mixed>}
     */
    public function envelope(): array
    {
        return [
            'id' => $this->event_id,
            'type' => $this->type,
            'version' => $this->version,
            'sequence' => $this->id,
            // ISO 8601 with microseconds and offset: 2026-12-28T15:42:10.123456+00:00
            'occurredAt' => $this->occurred_at->format('Y-m-d\TH:i:s.uP'),
            'payload' => $this->payload,
        ];
    }
}
