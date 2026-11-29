<?php

namespace App\Actions\Payment;

use App\Actions\Registration\CancelRegistration;
use App\Enums\RegistrationStatus;
use App\Exceptions\Payment\NothingToRefundException;
use App\Models\Refund;
use App\Models\Registration;
use App\Models\User;
use App\Services\RefundService;

/**
 * The organizer refunds a registration (and its guests) in full, at any time:
 * deadline or not, before or after the event. Registrations still holding a spot are
 * cancelled (seats released); past ones keep their status for the records.
 */
final class RefundRegistration
{
    public function __construct(
        private readonly CancelRegistration $cancellation,
        private readonly RefundService $refunds,
    ) {}

    /**
     * @return int amount being refunded (minor units)
     *
     * @throws NothingToRefundException
     */
    public function handle(Registration $registration, User $organizer): int
    {
        $people = collect([$registration])->merge($registration->guests()->get());

        if ($this->cancellation->paidAmount($people) === 0) {
            throw new NothingToRefundException;
        }

        $active = in_array($registration->status, RegistrationStatus::holdingSpot(), true)
            ? $this->cancellation->cancelWithGuests($registration)
            : collect();

        $refunded = (int) $this->refunds->refundRegistrations($people, Refund::REASON_ORGANIZER, $organizer)->sum('amount');

        $this->cancellation->notify($active->isNotEmpty() ? $active : collect([$registration]), $refunded);

        return $refunded;
    }
}
