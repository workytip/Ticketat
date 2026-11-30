<?php

namespace App\Observers;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Services\Integration\Outbox;
use App\Services\SeatingService;

/**
 * Reacts to every registration change, whatever caused it (attendee cancel, organizer
 * reject, payment expiry, a new registration): one place instead of every action.
 *
 * An *observer* is a class whose methods Laravel calls on model events: created() after
 * an insert, updated() after an update. It is attached with #[ObservedBy] on the model.
 * The calls happen inside the same database transaction as the save, so what the
 * observer writes (the outbox row, the freed seat) is committed or rolled back with it.
 *
 * Two jobs:
 * - free the seat when the registration stops holding a spot;
 * - write registration.changed to the outbox when a field the check-in service uses
 *   changed (ADR 0006).
 */
final class RegistrationObserver
{
    /**
     * Fields that are in the registration.changed payload. A change to anything else
     * (phone, job title) is not sent: the door does not need it.
     */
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
        // wasChanged(): did this save change the column (compared with before the save)
        if ($registration->wasChanged('status') && ! in_array($registration->status, RegistrationStatus::holdingSpot(), true)) {
            $this->seating->release([$registration]);
            // The cached seat is gone; the outbox payload below must not show it
            $registration->unsetRelation('seatAssignment');
        }

        if ($registration->wasChanged(self::SHARED)) {
            $this->outbox->registrationChanged($registration);
        }
    }
}
