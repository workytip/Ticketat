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
 * Creates refunds for paid registrations. The provider is called by the queued
 * ProcessRefund job (retried on errors), so cancelling never waits on a provider.
 *
 * Items are linked to their refund here, before any provider call: an item already
 * linked is never refunded again, whatever happens later.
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
            return collect($items)
                ->groupBy('payment_id')
                ->map(function (Collection $paymentItems, int $paymentId) use ($reason, $requestedBy): Refund {
                    $refund = Refund::create([
                        'payment_id' => $paymentId,
                        'amount' => $paymentItems->sum('amount'),
                        'reason' => $reason,
                        'status' => RefundStatus::Pending,
                        'requested_by' => $requestedBy?->id,
                    ]);

                    PaymentItem::whereKey($paymentItems->pluck('id'))->whereNull('refund_id')->update(['refund_id' => $refund->id]);

                    ProcessRefund::dispatch($refund)->afterCommit();

                    return $refund;
                })
                ->values();
        });
    }
}
