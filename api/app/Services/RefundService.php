<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Jobs\ProcessRefund;
use App\Models\PaymentItem;
use App\Models\Refund;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates refunds for paid registrations (docs/api/payments.md).
 *
 * The data: a Payment is one checkout (one card charge). It can pay for several
 * registrations (an invitee and their guests); each one is a PaymentItem with its amount.
 * A refund gives back the items of one payment, so cancelling one guest refunds only that
 * guest's item.
 *
 * Two decisions make refunds safe:
 *
 * 1. **The provider is called later, by a queued job (ProcessRefund).** Calling Stripe or
 *    Paymob inside the cancel request would make the attendee wait for it, and fail the
 *    cancellation when the provider is down. Instead the refund is recorded as "pending"
 *    and the job asks the provider, retrying with growing delays.
 * 2. **Items are linked to their refund here, before any provider call.** An item with a
 *    refund_id is never picked again (whereNull('refund_id') below), so cancelling twice,
 *    or two requests at once, can never refund the same money twice.
 */
final class RefundService
{
    /**
     * Refund whatever was paid for these registrations and not refunded yet.
     *
     * @param  iterable<Registration>  $registrations
     * @return Collection<int, Refund>
     */
    public function refundRegistrations(iterable $registrations, string $reason, ?User $requestedBy = null): Collection
    {
        $ids = collect($registrations)->pluck('id');

        $items = PaymentItem::whereIn('registration_id', $ids)
            ->whereNull('refund_id')
            ->whereHas('payment', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', [PaymentStatus::Succeeded, PaymentStatus::PartiallyRefunded]))
            ->get();

        return $this->refundItems($items, $reason, $requestedBy);
    }

    /**
     * One refund per payment for the given items.
     *
     * @param  iterable<PaymentItem>  $items
     * @return Collection<int, Refund>
     */
    public function refundItems(iterable $items, string $reason, ?User $requestedBy = null): Collection
    {
        return DB::transaction(function () use ($items, $reason, $requestedBy): Collection {
            // The items passed in were read earlier, maybe before another request refunded
            // them. Lock them and keep only those still unrefunded: a second request for the
            // same items waits here, then finds none and creates no refund. Without this, two
            // cancellations at the same moment would each create a refund for the full amount.
            $unrefunded = PaymentItem::whereKey(collect($items)->pluck('id'))
                ->whereNull('refund_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            return $unrefunded
                ->groupBy('payment_id')
                ->map(function (Collection $paymentItems, int $paymentId) use ($reason, $requestedBy): Refund {
                    // The amount comes from the locked rows, never from what the caller passed
                    $refund = Refund::create([
                        'payment_id' => $paymentId,
                        'amount' => $paymentItems->sum('amount'),
                        'reason' => $reason,
                        'status' => RefundStatus::Pending,
                        'requested_by' => $requestedBy?->id,
                    ]);

                    PaymentItem::whereKey($paymentItems->pluck('id'))->update(['refund_id' => $refund->id]);

                    // afterCommit: the job is queued only once this transaction commits.
                    // Queued earlier, a fast worker could run it before the refund row
                    // exists for it to read (or for a refund that was rolled back).
                    ProcessRefund::dispatch($refund)->afterCommit();

                    return $refund;
                })
                ->values();
        });
    }
}
