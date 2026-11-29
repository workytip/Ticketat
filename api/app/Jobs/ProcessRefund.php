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
 * Asks the provider for the money back. Retried with growing delays when the provider
 * is down; the idempotency key ("refund-{id}") makes retries safe. After the last
 * attempt the refund is marked failed so a person can look at it.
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
        $refund = $this->refund->fresh(['payment']);

        if ($refund->status !== RefundStatus::Pending) {
            return;
        }

        $refund->increment('attempts');

        $gateways->driver($refund->payment->gateway)->refund($refund->payment, $refund->amount, "refund-{$refund->id}");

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
