<?php

namespace App\Actions\Payment;

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\SoldOutException;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentItem;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use App\Services\Payments\PaymentManager;
use App\Services\Payments\WebhookEvent;
use App\Services\RegistrationWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Applies a verified provider webhook. Safe to receive the same event many times.
 *
 * Succeeded: each covered registration still awaiting payment is confirmed. If its hold
 * already ran out, it is confirmed only when its spot is still free (checked under the
 * ticket type lock); otherwise, or if it was cancelled meanwhile, that part is refunded.
 * Failed: the payment is marked failed; the hold stays until its own expiry, so the
 * attendee can try again.
 */
final class HandlePaymentWebhook
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const IGNORED = 'ignored';

    public function __construct(
        private readonly PaymentManager $gateways,
        private readonly RegistrationWriter $writer,
    ) {}

    public function handle(string $gateway, WebhookEvent $event): string
    {
        $payment = $event->checkoutReference
            ? Payment::withoutGlobalScopes()->where('gateway', $gateway)->where('gateway_reference', $event->checkoutReference)->first()
            : null;

        try {
            PaymentEvent::create([
                'gateway' => $gateway,
                'gateway_event_id' => $event->id,
                'type' => $event->type,
                'payment_id' => $payment?->id,
                'payload' => $event->payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return self::DUPLICATE;
        }

        if ($payment === null || $event->outcome === WebhookEvent::IGNORED) {
            return self::IGNORED;
        }

        return $event->outcome === WebhookEvent::SUCCEEDED
            ? $this->succeeded($payment, $event)
            : $this->failed($payment, $event);
    }

    private function succeeded(Payment $payment, WebhookEvent $event): string
    {
        $result = DB::transaction(function () use ($payment, $event): ?array {
            $payment = Payment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->first();

            // A failed checkout can still succeed later (async methods), a succeeded one cannot twice.
            if (! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
                return null;
            }

            $payment->update([
                'status' => PaymentStatus::Succeeded,
                'paid_at' => $event->occurredAt,
                'gateway_payment_id' => $event->gatewayPaymentId,
                'failure_reason' => null,
            ]);

            $items = $payment->items()->with('registration.ticketType')->get();
            $this->writer->lockTicketTypes($items->pluck('registration.ticket_type_id')->all());

            $confirmed = [];
            $lost = [];

            foreach ($items as $item) {
                // Re-read under the lock: it may have been cancelled or expired meanwhile.
                $item->registration->refresh();

                if ($this->canConfirm($item->registration)) {
                    $item->registration->moveTo(RegistrationStatus::Confirmed, ['confirmed_at' => now(), 'expires_at' => null]);
                    $confirmed[] = $item->registration;
                } else {
                    $lost[] = $item;
                }
            }

            return [$confirmed, $lost];
        });

        if ($result === null) {
            return self::IGNORED;
        }

        [$confirmed, $lost] = $result;

        if ($lost !== []) {
            $this->refundItems($payment->fresh(), $lost);
        }

        foreach ($confirmed as $registration) {
            if ($registration->email !== null) {
                Notification::route('mail', $registration->email)->notify(new RegistrationUpdated($registration));
            }
        }

        return self::PROCESSED;
    }

    /**
     * Still awaiting payment, and either still within its hold or its spot is still free.
     */
    private function canConfirm(Registration $registration): bool
    {
        if ($registration->status !== RegistrationStatus::AwaitingPayment) {
            return false;
        }

        if ($registration->expires_at?->isFuture()) {
            return true;
        }

        try {
            // The registration no longer counts (hold expired); is there still room for it?
            $this->writer->ensureSpots($registration->ticketType);

            return true;
        } catch (SoldOutException) {
            return false;
        }
    }

    /**
     * Paid for spots it could not get: give that part of the money back.
     *
     * @param  list<PaymentItem>  $items
     */
    private function refundItems(Payment $payment, array $items): void
    {
        $amount = array_sum(array_map(fn (PaymentItem $item) => $item->amount, $items));

        $this->gateways->driver($payment->gateway)->refund($payment, $amount);

        DB::transaction(function () use ($payment, $items, $amount): void {
            PaymentItem::whereKey(array_map(fn ($item) => $item->id, $items))->update(['refunded' => true]);

            $refunded = $payment->refunded_amount + $amount;
            $payment->update([
                'refunded_amount' => $refunded,
                'status' => $refunded >= $payment->amount ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
            ]);
        });
    }

    private function failed(Payment $payment, WebhookEvent $event): string
    {
        Payment::withoutGlobalScopes()
            ->whereKey($payment->id)
            ->where('status', PaymentStatus::Pending)
            ->update(['status' => PaymentStatus::Failed, 'failure_reason' => $event->failureReason ?? 'declined']);

        return self::PROCESSED;
    }
}
