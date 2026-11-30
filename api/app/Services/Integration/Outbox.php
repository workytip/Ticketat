<?php

namespace App\Services\Integration;

use App\Models\Event;
use App\Models\OutboxEvent;
use App\Models\Registration;
use Illuminate\Support\Str;

/**
 * Records integration events for other services (ADR 0006, docs/api/integration-events.md).
 *
 * **The problem the outbox solves.** When a registration is cancelled, two things must
 * happen: the database row changes, and the check-in service is told. Doing both directly
 * ("save, then publish to Redis") can go wrong in two ways:
 * - the save commits, then the process dies or Redis is down before publishing: the door
 *   never learns about the cancellation;
 * - publishing first, then the save fails (rolled back): the door refuses someone who is
 *   in fact still registered.
 * A database transaction cannot include Redis, so the two cannot be made atomic directly.
 *
 * **The fix (transactional outbox).** Write the event as a row in our own database
 * (outbox_events), *in the same transaction* as the change. Either both are committed or
 * neither is. A separate process (`php artisan outbox:relay`) then reads the rows and
 * publishes them; if the broker is down, the rows wait and are published later. Nothing
 * is lost and nothing is published for a change that did not happen.
 *
 * So: call it inside the transaction that makes the change (the observers and
 * SeatingService do).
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
