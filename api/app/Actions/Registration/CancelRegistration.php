<?php

namespace App\Actions\Registration;

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\RegistrationClosedException;
use App\Models\PaymentItem;
use App\Models\Refund;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use App\Services\RefundService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The attendee cancels before the event starts (POST /registrations/{reference}/cancel).
 *
 * What happens, in order:
 * 1. The registration (and its guests) move to "cancelled" in one transaction. The
 *    RegistrationObserver reacts to that change: it frees the seat and writes
 *    registration.changed to the outbox, so the door refuses the badge.
 * 2. If anything was paid and the refund deadline has not passed, a refund is created
 *    (the money itself is returned later by the ProcessRefund job).
 * 3. Everyone cancelled is emailed.
 *
 * Cancelling an invitee also cancels their guests (they came with the invitee).
 *
 * Paid registrations are refunded automatically when cancelled before the event's
 * refund deadline. After it (or without one), the money stays with the organizer.
 */
final class CancelRegistration
{
    public function __construct(private readonly RefundService $refunds) {}

    /**
     * refunded = amount being refunded, kept = paid amount not refunded (minor units).
     *
     * @return array{registration: Registration, refunded: int, kept: int}
     */
    public function handle(Registration $registration): array
    {
        if ($registration->event->starts_at->isPast()) {
            throw new RegistrationClosedException;
        }

        $cancelled = $this->cancelWithGuests($registration);
        $paid = $this->paidAmount($cancelled);

        // refundsOnCancellation(): the event has a refund deadline and it is still ahead
        $refunds = $registration->event->refundsOnCancellation() && $paid > 0
            ? $this->refunds->refundRegistrations($cancelled, Refund::REASON_ATTENDEE_CANCELLED)
            : collect();
        $refunded = (int) $refunds->sum('amount');

        $this->notify($cancelled, $refunded);

        return ['registration' => $registration, 'refunded' => $refunded, 'kept' => $paid - $refunded];
    }

    /**
     * Cancel the registration and its guests that still hold a spot. Public because the
     * organizer's refund flow (RefundRegistration) cancels the same way.
     *
     * @return Collection<int, Registration>
     */
    public function cancelWithGuests(Registration $registration): Collection
    {
        return DB::transaction(function () use ($registration): Collection {
            // The registration itself goes through the state machine (422 if already final);
            // only guests still holding a spot follow it.
            $people = collect([$registration])->merge($registration->guests()->holdingSpot()->get());

            return $people->each(fn (Registration $person) => $person->moveTo(RegistrationStatus::Cancelled, ['cancelled_at' => now(), 'expires_at' => null]));
        });
    }

    /**
     * What was paid for these registrations and not refunded yet (minor units).
     *
     * @param  Collection<int, Registration>  $registrations
     */
    public function paidAmount(Collection $registrations): int
    {
        return (int) PaymentItem::whereIn('registration_id', $registrations->pluck('id'))
            ->whereNull('refund_id')
            ->whereHas('payment', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', [PaymentStatus::Succeeded, PaymentStatus::PartiallyRefunded]))
            ->sum('amount');
    }

    /**
     * @param  Collection<int, Registration>  $cancelled
     */
    public function notify(Collection $cancelled, int $refunded): void
    {
        foreach ($cancelled as $index => $person) {
            if ($person->email !== null) {
                // The refund goes to whoever paid: mention it in the first (paying) person's email.
                Notification::route('mail', $person->email)->notify(new RegistrationUpdated($person, $index === 0 && $refunded > 0 ? $refunded : null));
            }
        }
    }
}
