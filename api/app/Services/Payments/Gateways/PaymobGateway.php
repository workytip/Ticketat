<?php

namespace App\Services\Payments\Gateways;

use App\Exceptions\Payment\InvalidWebhookException;
use App\Models\Payment;
use App\Services\Payments\CheckoutSession;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Paymob (Egypt): Intention API + Unified Checkout, transaction processed callbacks,
 * refunds. Amounts are in cents (piasters), like the rest of Ticketat.
 *
 * The flow: createCheckout() creates an "intention" (what to charge, for what) and gets a
 * client secret; the attendee is sent to Paymob's Unified Checkout page with it; when the
 * transaction is processed, Paymob POSTs a callback to /webhooks/paymob (parseWebhook).
 *
 * **How we know a callback really comes from Paymob (HMAC).** Anyone can POST to our
 * webhook URL and claim "payment succeeded". Paymob and we share a secret (the HMAC
 * secret, never sent over the wire). Paymob computes HMAC-SHA512(secret, some fields of
 * the transaction) and sends the result with the callback. We compute the same thing from
 * the fields we received; only someone who knows the secret can produce a matching value,
 * and changing any field (the amount, "success") changes the result.
 *
 * Webhook HMAC follows Paymob's "HMAC Transaction Callback" docs (checked 2026-11-29):
 * HMAC-SHA512 with the account HMAC secret over these fields of `obj`, concatenated in
 * this order, sent as the `hmac` query parameter.
 *
 * Not verified against the official reference (pages were unreadable): the intention
 * endpoint and fields, the unified checkout URL and the refund endpoint. Verify them in
 * the Paymob sandbox before going live; the base URL is configurable.
 */
final class PaymobGateway implements PaymentGateway
{
    /**
     * @var list<string>
     */
    public const HMAC_FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id',
        'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment',
        'is_voided', 'order.id', 'owner', 'pending', 'source_data.pan', 'source_data.sub_type',
        'source_data.type', 'success',
    ];

    /**
     * @param  list<int>  $integrationIds  Payment methods (card, wallets...) shown on the checkout page
     */
    public function __construct(
        private readonly string $secretKey,
        private readonly string $publicKey,
        private readonly string $hmacSecret,
        private readonly array $integrationIds,
        private readonly string $baseUrl = 'https://accept.paymob.com',
    ) {}

    public function name(): string
    {
        return 'paymob';
    }

    public function createCheckout(Payment $payment, array $lines): CheckoutSession
    {
        $minutes = (int) config('payments.checkout_minutes');
        [$firstName, $lastName] = array_pad(explode(' ', trim($payment->registration->name), 2), 2, 'NA');

        $intention = $this->http()->post('/v1/intention/', [
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'payment_methods' => $this->integrationIds,
            'items' => array_map(fn ($line) => [
                'name' => Str::limit($line->name, 50, ''),
                'amount' => $line->amount,
                'quantity' => 1,
            ], $lines),
            'billing_data' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $payment->registration->email ?? 'NA',
                'phone_number' => $payment->registration->phone ?? 'NA',
            ],
            'special_reference' => "ticketat-payment-{$payment->id}",
            'notification_url' => route('v1.webhooks.payments', 'paymob'),
            'redirection_url' => config('payments.success_url').'?payment='.$payment->id,
            'expiration' => $minutes * 60,
        ])->throw()->json();

        return new CheckoutSession(
            // Transaction callbacks carry obj.order.id, so the order id identifies the checkout
            reference: (string) $intention['intention_order_id'],
            url: "{$this->baseUrl}/unifiedcheckout/?publicKey={$this->publicKey}&clientSecret={$intention['client_secret']}",
            expiresAt: CarbonImmutable::now()->addMinutes($minutes),
        );
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $data = $request->json()->all();
        $obj = $data['obj'] ?? null;

        // Recompute the HMAC and compare in constant time (hash_equals), see the class comment
        if (! is_array($obj) || ! hash_equals(self::sign($obj, $this->hmacSecret), (string) $request->query('hmac'))) {
            throw new InvalidWebhookException;
        }

        $type = (string) ($data['type'] ?? '');
        // Only a finished transaction counts: pending ones, refunds and voids are not a
        // checkout result
        $outcome = match (true) {
            $type !== 'TRANSACTION', $obj['pending'] ?? false, $obj['is_refunded'] ?? false, $obj['is_voided'] ?? false => WebhookEvent::IGNORED,
            (bool) ($obj['success'] ?? false) => WebhookEvent::SUCCEEDED,
            default => WebhookEvent::FAILED,
        };

        return new WebhookEvent(
            // Paymob sends no event id; a transaction id + its state is unique per notification
            id: sprintf('txn-%s-%s', $obj['id'] ?? '?', md5(json_encode(Arr::only($obj, ['success', 'pending', 'is_refunded', 'is_voided'])))),
            outcome: $outcome,
            type: $type,
            checkoutReference: isset($obj['order']['id']) ? (string) $obj['order']['id'] : null,
            gatewayPaymentId: isset($obj['id']) ? (string) $obj['id'] : null,
            occurredAt: CarbonImmutable::parse($obj['created_at'] ?? 'now'),
            payload: $data,
            failureReason: $outcome === WebhookEvent::FAILED ? (string) ($obj['data']['message'] ?? 'declined') : null,
        );
    }

    /**
     * Paymob has no idempotency keys: ProcessRefund only calls this for a pending refund,
     * and the refund is marked done right after, which keeps retries from repeating it.
     */
    public function refund(Payment $payment, int $amount, string $idempotencyKey): void
    {
        $this->http()->post('/api/acceptance/void_refund/refund', [
            'transaction_id' => $payment->gateway_payment_id,
            'amount_cents' => $amount,
        ])->throw();
    }

    /**
     * HMAC-SHA512 of the documented fields of `obj`, in order. Booleans are "true"/"false".
     *
     * @param  array<string, mixed>  $obj
     */
    public static function sign(array $obj, string $secret): string
    {
        return hash_hmac('sha512', self::hmacString($obj), $secret);
    }

    /**
     * @param  array<string, mixed>  $obj
     */
    public static function hmacString(array $obj): string
    {
        return implode('', array_map(function (string $field) use ($obj): string {
            $value = Arr::get($obj, $field);

            return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }, self::HMAC_FIELDS));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withHeader('Authorization', "Token {$this->secretKey}")
            ->acceptJson()
            ->timeout(20);
    }
}
