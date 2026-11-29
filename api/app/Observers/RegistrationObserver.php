<?php

namespace App\Observers;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Services\SeatingService;

/**
 * Releases the seat whenever a registration stops holding a spot, whatever caused it
 * (attendee cancel, organizer reject, payment expiry). One place instead of every action.
 */
final class RegistrationObserver
{
    public function __construct(private readonly SeatingService $seating) {}

    public function updated(Registration $registration): void
    {
        if ($registration->wasChanged('status') && ! in_array($registration->status, RegistrationStatus::holdingSpot(), true)) {
            $this->seating->release([$registration]);
        }
    }
}
