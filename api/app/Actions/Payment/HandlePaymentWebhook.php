<?php

namespace App\Actions\Payment;

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\SoldOutException;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use App\Services\RefundService;
use App\Services\RegistrationWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\WebhookEvent;
use Workytip\EgyptPayments\Enums\PaymentStatus as GatewayStatus;

/**
 * Applies a verified provider webhook (docs/api/payments.md).
 *
 * **What a webhook is.** The attendee pays on the provider's page (Stripe, Paymob), not
 * on ours. When the payment succeeds or fails, the provider calls our URL
 * (POST /webhooks/{gateway}) to tell us. The gateway class has already checked the
 * request's signature before this runs (PaymentGateway::parseWebhook), so we know it
 * really comes from the provider.
 *
 * **Providers send the same webhook more than once** (they retry when our answer is slow
 * or lost), so this must be safe to receive many times (idempotent). Every event is
 * stored in payment_events, whose (gateway, gateway_event_id) is unique: the second copy
 * fails to insert and is answered "duplicate" without doing anything again.
 *
 * What it does:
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
        private readonly RegistrationWriter $writer,
        private readonly RefundService $refunds,
    ) {}

    public function handle(string $gateway, WebhookEvent $event): string
    {
        // Find the payment by a value the gateway's signature covers. Usually that is the
        // reference we sent with the checkout ("ticketat-payment-42"). Paymob does not sign
        // it (only its own order id): someone holding a real Paymob callback could change the
        // reference to point at another payment. So when the reference is unsigned, the
        // payment is found by the gateway's own id instead, stored when the checkout opened.
        $payment = $event->isSigned('reference')
            ? Payment::findByCheckoutReference($event->reference)
            : ($event->gatewayReference !== null
                ? Payment::withoutGlobalScopes()->where('gateway', $gateway)->where('gateway_reference', $event->gatewayReference)->first()
                : null);
        // A payment of another gateway is not ours to change
        if ($payment?->gateway !== $gateway) {
            $payment = null;
        }

        // Recording the event first is the duplicate check (unique index), and keeps the
        // raw payload for debugging
        try {
            PaymentEvent::create([
                'gateway' => $gateway,
                'gateway_event_id' => $event->id,
                'type' => $event->status->value,
                'payment_id' => $payment?->id,
                'payload' => $event->raw,
            ]);
        } catch (UniqueConstraintViolationException) {
            return self::DUPLICATE;
        }

        // Not ours (no payment with this reference), or not a result to act on (pending,
        // refunded, voided: Ticketat records refunds itself, from its own requests)
        if ($payment === null || ! in_array($event->status, [GatewayStatus::Succeeded, GatewayStatus::Failed], true)) {
            return self::IGNORED;
        }

        // A success for another amount than the one we asked for is never applied: the
        // signature proves who sent it, not that it pays for this exact checkout
        if ($event->status === GatewayStatus::Succeeded && $event->money !== null && ! $event->money->equals(new Money($payment->amount, $payment->currency))) {
            Log::error('Payment webhook amount does not match the payment', ['payment' => $payment->id, 'gateway' => $gateway, 'amount' => $event->money->amount, 'currency' => $event->money->currency]);

            return self::IGNORED;
        }

        return $event->status === GatewayStatus::Succeeded
            ? $this->succeeded($payment, $event)
            : $this->failed($payment, $event);
    }

    /**
     * The money arrived: confirm the registrations it pays for.
     *
     * The hard case is a **late payment**. A registration awaiting payment holds its spot
     * only until expires_at; the attendee may pay after that, while someone else has taken
     * the last spot. Then we have their money but no spot to give: that part is refunded
     * (REASON_LATE_PAYMENT) instead of overselling.
     */
    private function succeeded(Payment $payment, WebhookEvent $event): string
    {
        $result = DB::transaction(function () use ($payment, $event): ?array {
            // Lock the payment row: two copies of the webhook processed at the same moment
            // (different event ids, same payment) are handled one after the other
            $payment = Payment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->first();

            // A failed checkout can still succeed later (async methods), a succeeded one cannot twice.
            if (! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
                // The same success again (another copy of the webhook) changes nothing. But a
                // success for *another* transaction means the customer was charged twice for
                // one checkout. Gateways normally prevent it; if it happens, the money must go
                // back, and that needs a person: it is logged as critical with what to refund.
                if ($event->transactionId !== null && $payment->gateway_payment_id !== null && $event->transactionId !== $payment->gateway_payment_id) {
                    Log::critical('Second successful charge for one payment: refund it by hand', [
                        'payment' => $payment->id, 'gateway' => $payment->gateway,
                        'paid_transaction' => $payment->gateway_payment_id, 'second_transaction' => $event->transactionId,
                        'amount' => $event->money?->amount, 'currency' => $event->money?->currency,
                    ]);
                }

                return null;
            }

            $payment->update([
                'status' => PaymentStatus::Succeeded,
                'paid_at' => $event->occurredAt,
                'gateway_payment_id' => $event->transactionId,
                // The gateway's id of the paid order, which refunds need (Kashier's order id
                // differs from the session id stored when the checkout was opened)
                'gateway_reference' => $event->gatewayReference ?? $payment->gateway_reference,
                'failure_reason' => null,
            ]);

            // Lock the ticket types, as when registering: counting free spots for a late
            // payment must not race with new registrations (see RegistrationWriter)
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

        // After the transaction: refunds and emails are side effects that must only happen
        // once the confirmations are committed
        if ($lost !== []) {
            // Paid for spots it could not get: give that part of the money back.
            $this->refunds->refundItems($lost, Refund::REASON_LATE_PAYMENT);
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
     * The payment failed (card declined). Only a pending payment becomes failed: a late
     * "failed" event never overwrites a success. The registration keeps its spot until its
     * own expires_at, so the attendee can try again with another card.
     */
    private function failed(Payment $payment, WebhookEvent $event): string
    {
        Payment::withoutGlobalScopes()
            ->whereKey($payment->id)
            ->where('status', PaymentStatus::Pending)
            ->update(['status' => PaymentStatus::Failed, 'failure_reason' => $event->failureReason ?? 'declined']);

        return self::PROCESSED;
    }
}
