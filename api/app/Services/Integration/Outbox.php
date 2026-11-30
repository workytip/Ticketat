<?php

namespace App\Services\Integration;

use App\Models\Event;
use App\Models\OutboxEvent;
use App\Models\Registration;
use Illuminate\Support\Str;

/**
 * Records integration events for other services (ADR 0006).
 *
 * Call it inside the transaction that makes the change: the event is committed with the
 * change or not at all, and `outbox:relay` publishes it afterwards.
 *
 * Events carry the whole current state of what changed (event-carried state transfer),
 * not a diff: a consumer can apply the latest one it has seen and ignore older ones by
 * `sequence`, so duplicates and replays are harmless.
 */
final class Outbox
{
    /** A registration was created or changed (status, seat, details). */
    public const REGISTRATION_CHANGED = 'registration.changed';

    /** An event was created or changed (times, title, status). */
    public const EVENT_CHANGED = 'event.changed';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(string $type, int $version, array $payload): OutboxEvent
    {
        return OutboxEvent::create([
            'event_id' => (string) Str::uuid7(),
            'type' => $type,
            'version' => $version,
            'payload' => $payload,
            'occurred_at' => now(),
        ]);
    }

    public function registrationChanged(Registration $registration): void
    {
        $this->record(self::REGISTRATION_CHANGED, 1, $this->registrationPayload($registration));
    }

    public function eventChanged(Event $event): void
    {
        $this->record(self::EVENT_CHANGED, 1, $this->eventPayload($event));
    }

    /**
     * registration.changed v1. Only what the door needs: whether this person may enter,
     * and what to show the staff when they do. Never contact details.
     *
     * @return array<string, mixed>
     */
    public function registrationPayload(Registration $registration): array
    {
        $registration->loadMissing(['event', 'ticketType', 'host', 'seatAssignment.seat.section']);
        $seat = $registration->seatAssignment?->seat;

        return [
            'registrationId' => $registration->id,
            'reference' => $registration->reference,
            'eventId' => $registration->event_id,
            'organizationId' => $registration->event->organization_id,
            'status' => $registration->status->value,
            'name' => $registration->name,
            'company' => $registration->company,
            'ticketType' => $registration->ticketType->name,
            'seat' => $seat ? "{$seat->section->name} · {$seat->label}" : null,
            'guestOf' => $registration->host?->reference,
        ];
    }

    /**
     * event.changed v1. The check-in window is computed here, so the API stays the only
     * place that knows the rule (CHECK_IN_OPENS_MINUTES_BEFORE).
     *
     * @return array<string, mixed>
     */
    public function eventPayload(Event $event): array
    {
        return [
            'eventId' => $event->id,
            'organizationId' => $event->organization_id,
            'title' => $event->title,
            'status' => $event->status->value,
            'startsAt' => $event->starts_at->toIso8601String(),
            'endsAt' => $event->ends_at->toIso8601String(),
            'timezone' => $event->timezone,
            'checkInOpensAt' => $event->starts_at->copy()->subMinutes(config('badges.check_in_opens_minutes_before'))->toIso8601String(),
            'checkInClosesAt' => $event->ends_at->toIso8601String(),
        ];
    }
}
