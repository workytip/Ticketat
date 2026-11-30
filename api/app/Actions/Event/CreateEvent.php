<?php

namespace App\Actions\Event;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Support\UniqueSlug;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Creates a draft event with a globally unique slug.
 */
final class CreateEvent
{
    /**
     * @param  array{venue_id: int, title: string, description?: string|null, access_mode: string, seating_mode: string, currency?: string|null, starts_at: string, ends_at: string, timezone?: string|null}  $data
     */
    public function handle(array $data): Event
    {
        // With its outbox row (EventObserver), or not at all
        return DB::transaction(fn () => Event::create([
            ...$data,
            'slug' => UniqueSlug::for($data['title'], Event::withoutGlobalScopes(), 'event'),
            'currency' => strtoupper($data['currency'] ?? 'EGP'),
            'timezone' => $data['timezone'] ?? 'Africa/Cairo',
            'starts_at' => self::toUtc($data['starts_at']),
            'ends_at' => self::toUtc($data['ends_at']),
            'refund_deadline' => isset($data['refund_deadline']) ? self::toUtc($data['refund_deadline']) : null,
            'status' => EventStatus::Draft,
        ]));
    }

    /**
     * "2026-12-01T19:00:00+02:00" must be stored as 17:00 UTC. Eloquent formats a Carbon
     * instance in its own timezone, so without this the +02:00 would be dropped and the
     * event would silently move two hours.
     */
    public static function toUtc(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value)->utc();
    }
}
