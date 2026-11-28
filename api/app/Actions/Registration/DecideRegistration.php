<?php

namespace App\Actions\Registration;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\Notification;

/**
 * The organizer approves or rejects a pending_approval registration.
 * Approving a paid ticket moves it to awaiting_payment with a longer payment window,
 * because the attendee has to come back from the email.
 */
final class DecideRegistration
{
    public function approve(Registration $registration, User $organizer): Registration
    {
        $paid = ! $registration->ticketType->isFree();

        $registration->moveTo($paid ? RegistrationStatus::AwaitingPayment : RegistrationStatus::Confirmed, [
            'decided_at' => now(),
            'decided_by' => $organizer->id,
            'expires_at' => $paid ? now()->addHours(config('registrations.payment_window_after_approval_hours')) : null,
            'confirmed_at' => $paid ? null : now(),
        ]);

        return $this->notify($registration);
    }

    public function reject(Registration $registration, User $organizer, ?string $reason): Registration
    {
        $registration->moveTo(RegistrationStatus::Rejected, [
            'decided_at' => now(),
            'decided_by' => $organizer->id,
            'rejection_reason' => $reason,
        ]);

        return $this->notify($registration);
    }

    private function notify(Registration $registration): Registration
    {
        if ($registration->email !== null) {
            Notification::route('mail', $registration->email)->notify(new RegistrationUpdated($registration));
        }

        return $registration;
    }
}
