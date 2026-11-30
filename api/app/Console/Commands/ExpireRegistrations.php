<?php

namespace App\Console\Commands;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Marks unpaid registrations past their payment window as expired and emails the attendee.
 * Scheduled every minute (routes/console.php). Capacity does not wait for it:
 * Registration::holdingSpot() already ignores expired holds.
 */
#[Signature('registrations:expire')]
#[Description('Expire unpaid registrations whose payment window has passed')]
final class ExpireRegistrations extends Command
{
    public function handle(): int
    {
        $expired = 0;

        // Every organization on purpose: this is a platform-wide maintenance job.
        Registration::withoutGlobalScopes()
            ->where('status', RegistrationStatus::AwaitingPayment)
            ->where('expires_at', '<=', now())
            // chunkById: 200 rows at a time, by id, instead of loading thousands into memory.
            // By id (not by page number) because each one changes status and drops out of
            // the query: "page 2" would skip rows.
            ->chunkById(200, function ($registrations) use (&$expired): void {
                foreach ($registrations as $registration) {
                    // Through the state machine: the observer frees the seat and tells the
                    // check-in service, as for any other status change
                    $registration->moveTo(RegistrationStatus::Expired);
                    if ($registration->email !== null) {
                        Notification::route('mail', $registration->email)->notify(new RegistrationUpdated($registration));
                    }
                    $expired++;
                }
            });

        $this->info("Expired {$expired} registration(s).");

        return self::SUCCESS;
    }
}
