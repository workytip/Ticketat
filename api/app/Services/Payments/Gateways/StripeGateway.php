<?php

namespace App\Services\Payments\Gateways;

use App\Exceptions\Payment\InvalidWebhookException;
use App\Models\Payment;
use App\Services\Payments\CheckoutSession;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Stripe Checkout (hosted payment page). Use test mode keys (sk_test_...) during development.
 *
 * Webhook events used:
 *   checkout.session.completed (payment_status = paid) → succeeded
 *   checkout.session.async_payment_succeeded          → succeeded
 *   checkout.session.async_payment_failed             → failed
 *   checkout.session.expired                          → failed
 */
final class StripeGateway implements PaymentGateway
{
    public function __construct(
        private readonly StripeClient $stripe,
        private readonly string $webhookSecret,
    ) {}

    public function name(): string
    {
        return 'stripe';
    }

    public function createCheckout(Payment $payment, array $lines): CheckoutSession
    {
        $expiresAt = CarbonImmutable::now()->addMinutes(max(30, config('payments.checkout_minutes')));

        $session = $this->stripe->checkout->sessions->create([
            'mode' => 'payment',
            'client_reference_id' => (string) $payment->id,
            'metadata' => ['payment_id' => (string) $payment->id],
            'customer_email' => $payment->registration->email,
            'line_items' => array_map(fn ($line) => [
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($payment->currency),
                    'unit_amount' => $line->amount,
                    'product_data' => ['name' => $line->name],
                ],
            ], $lines),
            'success_url' => config('payments.success_url').'?payment='.$payment->id,
            'cancel_url' => config('payments.cancel_url').'?payment='.$payment->id,
            'expires_at' => $expiresAt->timestamp,
        ], ['idempotency_key' => "checkout-{$payment->id}"]);

        return new CheckoutSession($session->id, $session->url, $expiresAt);
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $this->webhookSecret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            throw new InvalidWebhookException;
        }

        $session = $event->data->object;

        $outcome = match ($event->type) {
            'checkout.session.completed' => $session->payment_status === 'paid' ? WebhookEvent::SUCCEEDED : WebhookEvent::IGNORED,
            'checkout.session.async_payment_succeeded' => WebhookEvent::SUCCEEDED,
            'checkout.session.async_payment_failed', 'checkout.session.expired' => WebhookEvent::FAILED,
            default => WebhookEvent::IGNORED,
        };

        return new WebhookEvent(
            id: $event->id,
            outcome: $outcome,
            type: $event->type,
            checkoutReference: str_starts_with($event->type, 'checkout.session.') ? $session->id : null,
            gatewayPaymentId: $session->payment_intent ?? null,
            occurredAt: CarbonImmutable::createFromTimestamp($event->created),
            payload: $event->toArray(),
            failureReason: $event->type === 'checkout.session.expired' ? 'expired' : null,
        );
    }

    public function refund(Payment $payment, int $amount): void
    {
        $this->stripe->refunds->create(
            ['payment_intent' => $payment->gateway_payment_id, 'amount' => $amount],
            // Same payment + same running total = same refund, even if retried
            ['idempotency_key' => 'refund-'.$payment->id.'-'.(int) $payment->refunded_amount.'-'.$amount],
        );
    }
}
