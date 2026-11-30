<?php

namespace App\Services\Payments;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;
use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\Data\Checkout;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Item;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\PaymentInfo;
use Workytip\EgyptPayments\Data\Refund;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Data\WebhookEvent;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

/**
 * Stripe Checkout (hosted payment page), as a gateway of workytip/laravel-egypt-payments.
 *
 * Stripe is not an Egyptian gateway, so it is not in the package: Ticketat adds it with
 * EgyptPayments::extend('stripe', ...) (AppServiceProvider). Implementing the package's
 * Gateway interface is all it takes; checkout, webhooks and refunds use it like Paymob or
 * Kashier. Use test mode keys (sk_test_...) during development.
 *
 * Webhook events used:
 *   checkout.session.completed (payment_status = paid) → succeeded
 *   checkout.session.async_payment_succeeded          → succeeded
 *   checkout.session.async_payment_failed             → failed
 *   checkout.session.expired                          → failed
 */
final class StripeGateway implements Gateway
{
    public function __construct(
        private readonly StripeClient $stripe,
        private readonly string $webhookSecret,
        private readonly ?string $cancelUrl = null,
    ) {}

    public function name(): string
    {
        return 'stripe';
    }

    public function createCheckout(CheckoutRequest $request): Checkout
    {
        // Stripe refuses a checkout session that expires in less than 30 minutes
        $expiresAt = CarbonImmutable::now()->addMinutes(max(30, $request->expiresInMinutes));

        try {
            $session = $this->stripe->checkout->sessions->create(array_filter([
                'mode' => 'payment',
                // Comes back in every webhook of this session: how it finds its payment
                'client_reference_id' => $request->reference,
                'metadata' => ['reference' => $request->reference],
                'customer_email' => $request->customer->email,
                'line_items' => array_map(fn (Item $item) => [
                    'quantity' => $item->quantity,
                    'price_data' => [
                        'currency' => strtolower($request->money->currency),
                        'unit_amount' => $item->amount,
                        'product_data' => ['name' => $item->name],
                    ],
                ], $request->itemsOrSingleLine()),
                'success_url' => $request->returnUrl,
                'cancel_url' => $this->cancelUrl ?? $request->returnUrl,
                'expires_at' => $expiresAt->timestamp,
            ]), [
                // Same key for the same checkout: a retried request after a timeout returns
                // the session already created instead of a second one
                'idempotency_key' => "checkout-{$request->reference}",
            ]);
        } catch (ApiErrorException $e) {
            throw new GatewayException('stripe', $e->getMessage(), $e->getHttpStatus(), previous: $e);
        }

        return new Checkout($session->url, $session->id, $expiresAt, $session->toArray());
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        // Stripe signs every webhook with the endpoint's secret (Stripe-Signature header,
        // which includes a timestamp so an old request cannot be replayed)
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $this->webhookSecret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            throw InvalidSignatureException::for('stripe');
        }

        $session = $event->data->object;
        $status = match ($event->type) {
            'checkout.session.completed' => $session->payment_status === 'paid' ? PaymentStatus::Succeeded : PaymentStatus::Pending,
            'checkout.session.async_payment_succeeded' => PaymentStatus::Succeeded,
            'checkout.session.async_payment_failed', 'checkout.session.expired' => PaymentStatus::Failed,
            default => PaymentStatus::Ignored,
        };
        $isSession = str_starts_with($event->type, 'checkout.session.');

        return new WebhookEvent(
            gateway: 'stripe',
            id: $event->id,
            status: $status,
            reference: $isSession ? ($session->client_reference_id ?? $session->metadata['reference'] ?? null) : null,
            gatewayReference: $isSession ? $session->id : null,
            transactionId: $isSession ? ($session->payment_intent ?? null) : null,
            money: $isSession && isset($session->amount_total) ? new Money((int) $session->amount_total, strtoupper((string) $session->currency)) : null,
            occurredAt: CarbonImmutable::createFromTimestamp($event->created),
            failureReason: $event->type === 'checkout.session.expired' ? 'expired' : null,
            raw: $event->toArray(),
        );
    }

    /**
     * Not used by Ticketat (webhooks are the source of truth), so not implemented.
     */
    public function status(string $reference): PaymentInfo
    {
        throw new GatewayException('stripe', 'status() is not implemented for Stripe in Ticketat.');
    }

    /**
     * Refunds the payment intent. The idempotency key makes a retried refund (ProcessRefund
     * after a timeout) happen only once.
     */
    public function refund(RefundRequest $request): Refund
    {
        try {
            $refund = $this->stripe->refunds->create(
                ['payment_intent' => $request->transactionId, 'amount' => $request->money->amount],
                array_filter(['idempotency_key' => $request->idempotencyKey]),
            );
        } catch (ApiErrorException $e) {
            throw new GatewayException('stripe', $e->getMessage(), $e->getHttpStatus(), previous: $e);
        }

        return new Refund($refund->id, $refund->toArray());
    }
}
