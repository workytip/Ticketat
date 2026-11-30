<?php

namespace App\Services\Integration\Handlers;

use App\Events\AttendeeCheckedIn;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Services\Integration\PermanentEventFailure;
use App\Services\MembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;

/**
 * attendee.checked_in v1: the check-in service let someone in. The API keeps its own copy
 * for the dashboard and the attendee list, and broadcasts it on the live channel.
 *
 * Idempotent: a check-in is a fact that never changes, and a registration enters once
 * (unique registration_id), so a second delivery finds it there and does nothing.
 */
final class RecordCheckIn
{
    private const REQUIRED = ['registrationId', 'eventId', 'method', 'scannedBy', 'checkedInAt'];

    public function __construct(private readonly MembershipService $memberships) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __invoke(array $payload): void
    {
        foreach (self::REQUIRED as $field) {
            if (! isset($payload[$field])) {
                throw new PermanentEventFailure("attendee.checked_in without {$field}");
            }
        }

        // Not tenant-scoped here: a consumer has no current organization
        $registration = Registration::withoutGlobalScopes()->with('ticketType')
            ->where('event_id', $payload['eventId'])->find($payload['registrationId']);

        if (! $registration) {
            // Deleted since (the event was deleted): nothing to show it on
            Log::info('Check-in for an unknown registration skipped', ['registrationId' => $payload['registrationId']]);

            return;
        }

        if ($registration->checkIn()->exists()) {
            return;
        }

        $scanner = $payload['scannedBy'];

        try {
            $checkIn = CheckIn::create([
                'event_id' => $registration->event_id,
                'registration_id' => $registration->id,
                // The member or device may have been removed since: the name is then unknown
                'checked_in_by' => $scanner['type'] === 'member' && User::whereKey($scanner['id'])->exists() ? (int) $scanner['id'] : null,
                'scanner_client_id' => $scanner['type'] === 'device' && Passport::client()->newQuery()->whereKey($scanner['id'])->exists() ? $scanner['id'] : null,
                'gate' => $payload['gate'] ?? null,
                'method' => $payload['method'],
                'created_at' => CarbonImmutable::parse($payload['checkedInAt']),
            ]);
        } catch (UniqueConstraintViolationException) {
            // The same event handled at the same time by another consumer
            return;
        }

        $event = Event::withoutGlobalScopes()->with('organization')->findOrFail($registration->event_id);
        $totals = $this->memberships->inOrganization($event->organization, fn () => $event->checkInTotals());
        AttendeeCheckedIn::dispatch($checkIn->setRelation('registration', $registration), $totals);
    }
}
