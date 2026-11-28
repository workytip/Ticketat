<?php

namespace App\Actions\Registration;

use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\RegistrationClosedException;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The attendee cancels before the event starts; the spot is released.
 * Cancelling an invitee also cancels their guests (they came with the invitee).
 * Refunds for paid registrations come with the payments phase.
 */
final class CancelRegistration
{
    public function handle(Registration $registration): Registration
    {
        if ($registration->event->starts_at->isPast()) {
            throw new RegistrationClosedException;
        }

        $cancelled = DB::transaction(function () use ($registration): array {
            $guests = $registration->guests()->holdingSpot()->get();

            foreach ([$registration, ...$guests] as $item) {
                $item->moveTo(RegistrationStatus::Cancelled, ['cancelled_at' => now(), 'expires_at' => null]);
            }

            return [$registration, ...$guests];
        });

        foreach ($cancelled as $item) {
            if ($item->email !== null) {
                Notification::route('mail', $item->email)->notify(new RegistrationUpdated($item));
            }
        }

        return $registration;
    }
}
