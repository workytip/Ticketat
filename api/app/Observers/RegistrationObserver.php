<?php

namespace App\Observers;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Services\Integration\Outbox;
use App\Services\SeatingService;

/**
 * Releases the seat whenever a registration stops holding a spot, whatever caused it
 * (attendee cancel, organizer reject, payment expiry). One place instead of every action.
 */
final class RegistrationObserver
{
    /** Fields that are in the registration.changed payload. */
    private const SHARED = ['status', 'name', 'company', 'ticket_type_id', 'host_registration_id'];

    public function __construct(
        private readonly SeatingService $seating,
        private readonly Outbox $outbox,
    ) {}

    public function created(Registration $registration): void
    {
        $this->outbox->registrationChanged($registration);
    }

    public function updated(Registration $registration): void
    {
        if ($registration->wasChanged('status') && ! in_array($registration->status, RegistrationStatus::holdingSpot(), true)) {
            $this->seating->release([$registration]);
            $registration->unsetRelation('seatAssignment');
        }

        if ($registration->wasChanged(self::SHARED)) {
            $this->outbox->registrationChanged($registration);
        }
    }
}
