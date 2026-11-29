<?php

namespace App\Services\Payments\Gateways;

use App\Exceptions\Payment\InvalidWebhookException;
use App\Models\Payment;
use App\Services\Payments\CheckoutSession;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A pretend provider for local development and tests: no account, no network.
 *
 * The "checkout page" is an API route (FakeGatewayController) where one request pays or
 * fails the payment. Its webhooks are signed with HMAC-SHA256 of the body using APP_KEY,
 * so the webhook path is exercised exactly like a real provider's.
 */
final class FakeGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    public function name(): string
    {
        return 'fake';
    }

    public function createCheckout(Payment $payment, array $lines): CheckoutSession
    {
        $reference = 'fake_'.Str::random(24);

        return new CheckoutSession(
            reference: $reference,
            url: route('v1.fake-gateway.show', $reference),
            expiresAt: CarbonImmutable::now()->addMinutes(config('payments.checkout_minutes')),
        );
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $body = $request->getContent();

        if (! hash_equals(self::sign($body), (string) $request->header(self::SIGNATURE_HEADER))) {
            throw new InvalidWebhookException;
        }

        $data = json_decode($body, true) ?? throw new InvalidWebhookException;

        return new WebhookEvent(
            id: $data['id'],
            outcome: match ($data['type']) {
                'payment.succeeded' => WebhookEvent::SUCCEEDED,
                'payment.failed' => WebhookEvent::FAILED,
                default => WebhookEvent::IGNORED,
            },
            type: $data['type'],
            checkoutReference: $data['reference'] ?? null,
            gatewayPaymentId: isset($data['reference']) ? 'fakepay_'.$data['reference'] : null,
            occurredAt: CarbonImmutable::parse($data['created_at'] ?? 'now'),
            payload: $data,
            failureReason: $data['reason'] ?? null,
        );
    }

    public function refund(Payment $payment, int $amount, string $idempotencyKey): void
    {
        Log::info('Fake gateway refund', ['payment' => $payment->id, 'amount' => $amount, 'key' => $idempotencyKey]);
    }

    /**
     * Build a signed webhook request body, as the fake provider would send it.
     *
     * @return array{body: string, signature: string}
     */
    public static function webhook(string $reference, string $type, ?string $reason = null): array
    {
        $body = json_encode([
            'id' => 'evt_fake_'.Str::random(16),
            'type' => $type,
            'reference' => $reference,
            'reason' => $reason,
            'created_at' => now()->toIso8601String(),
        ]);

        return ['body' => $body, 'signature' => self::sign($body)];
    }

    private static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, (string) config('app.key'));
    }
}
