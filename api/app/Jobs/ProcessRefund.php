<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Services\Payments\PaymentManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Asks the provider for the money back (queued by RefundService, run by `queue:work`).
 *
 * Retries: when the provider call throws, Laravel's queue runs the job again, up to
 * $tries times, waiting $backoff between attempts (1 min, 5 min, 15 min, 1 h). After the
 * last attempt, failed() marks the refund failed so a person can look at it.
 *
 * **Idempotency key, why retries are safe.** A timeout does not tell us whether the
 * provider refunded or not: the request may have succeeded and only the answer was lost.
 * Retrying blindly could refund twice. So every call sends the same key, "refund-{id}":
 * the provider remembers keys it has seen and answers a repeated one with the first
 * result instead of refunding again.
 */
final class ProcessRefund implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @var list<int> seconds between attempts
     */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public Refund $refund) {}

    public function handle(PaymentManager $gateways): void
    {
        // fresh(): read the current row, not the copy serialized when the job was queued
        $refund = $this->refund->fresh(['payment']);

        // Already done (or given up on) by an earlier attempt: nothing to do
        if ($refund->status !== RefundStatus::Pending) {
            return;
        }

        $refund->increment('attempts');

        $gateways->driver($refund->payment->gateway)->refund($refund->payment, $refund->amount, "refund-{$refund->id}");

        // The provider said yes: record it, all together
        DB::transaction(function () use ($refund): void {
            $refund->update(['status' => RefundStatus::Succeeded, 'completed_at' => now(), 'last_error' => null]);
            $refund->items()->update(['refunded' => true]);

            $payment = $refund->payment;
            $refunded = $payment->refunded_amount + $refund->amount;
            $payment->update([
                'refunded_amount' => $refunded,
                'status' => $refunded >= $payment->amount ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
            ]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $this->refund->update([
            'status' => RefundStatus::Failed,
            'last_error' => mb_substr((string) $exception?->getMessage(), 0, 250),
        ]);
    }
}
