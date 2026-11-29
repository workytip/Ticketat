<?php

namespace App\Services\Payments;

use App\Exceptions\Payment\InvalidWebhookException;
use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * Strategy interface: every payment provider (Stripe, Paymob, Fake) implements it,
 * and the rest of the app only talks to this interface. Adding a provider means
 * adding a class, not changing checkout or webhook code (Open/Closed).
 */
interface PaymentGateway
{
    /**
     * Name stored on payments and used in the webhook URL: /webhooks/{name}.
     */
    public function name(): string;

    /**
     * Create a hosted checkout page for the payment.
     *
     * @param  list<CheckoutLine>  $lines
     */
    public function createCheckout(Payment $payment, array $lines): CheckoutSession;

    /**
     * Verify the webhook really comes from the provider and translate it.
     *
     * @throws InvalidWebhookException when the signature or payload is invalid
     */
    public function parseWebhook(Request $request): WebhookEvent;

    /**
     * Refund part or all of a succeeded payment (minor units).
     * The same key must never refund twice, even when the call is retried.
     */
    public function refund(Payment $payment, int $amount, string $idempotencyKey): void;
}
