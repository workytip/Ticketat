<?php

namespace App\Actions\Registration;

use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\RegistrationClosedException;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\Notification;

/**
 * The attendee cancels before the event starts; the spot is released.
 * Refunds for paid registrations come with the payments phase.
 */
final class CancelRegistration
{
    public function handle(Registration $registration): Registration
    {
        if ($registration->event->starts_at->isPast()) {
            throw new RegistrationClosedException;
        }

        $registration->moveTo(RegistrationStatus::Cancelled, ['cancelled_at' => now(), 'expires_at' => null]);

        Notification::route('mail', $registration->email)->notify(new RegistrationUpdated($registration));

        return $registration;
    }
}
