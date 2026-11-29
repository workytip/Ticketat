<?php

use App\Exceptions\Payment\InvalidWebhookException;
use App\Models\Payment;
use App\Services\Payments\CheckoutLine;
use App\Services\Payments\Gateways\StripeGateway;
use App\Services\Payments\WebhookEvent;
use Illuminate\Http\Request;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;

/**
 * Records Stripe API calls instead of sending them, and answers with a canned response.
 */
final class RecordingStripeClient implements ClientInterface
{
    /** @var list<array{method: string, url: string, params: array<string, mixed>, headers: list<string>}> */
    public array $calls = [];

    public function __construct(private readonly array $response) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->calls[] = ['method' => $method, 'url' => $absUrl, 'params' => $params, 'headers' => $headers];

        return [json_encode($this->response), 200, []];
    }
}

function stripeWebhook(array $event, string $secret = 'whsec_test'): Request
{
    $body = json_encode($event);
    $timestamp = time();

    return Request::create('/', 'POST', server: [
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret),
    ], content: $body);
}

function sessionEvent(string $type, array $session = []): array
{
    return [
        'id' => 'evt_123', 'object' => 'event', 'type' => $type, 'created' => 1764400000,
        'data' => ['object' => array_merge(['id' => 'cs_test_1', 'object' => 'checkout.session', 'payment_status' => 'paid', 'payment_intent' => 'pi_1'], $session)],
    ];
}

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('creates a Checkout Session with server-side line items', function () {
    $http = new RecordingStripeClient(['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);
    ApiRequestor::setHttpClient($http);
    $payment = Payment::factory()->create(['currency' => 'EGP']);

    $session = (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))
        ->createCheckout($payment, [new CheckoutLine('Summit · VIP · Sara', 500000)]);

    expect($session->reference)->toBe('cs_test_1')
        ->and($session->url)->toBe('https://checkout.stripe.com/c/pay/cs_test_1')
        ->and($http->calls[0]['url'])->toEndWith('/v1/checkout/sessions')
        ->and($http->calls[0]['params']['line_items'][0]['price_data'])->toBe([
            'currency' => 'egp', 'unit_amount' => 500000, 'product_data' => ['name' => 'Summit · VIP · Sara'],
        ])
        ->and($http->calls[0]['params']['metadata'])->toBe(['payment_id' => (string) $payment->id])
        ->and(implode("\n", $http->calls[0]['headers']))->toContain("Idempotency-Key: checkout-{$payment->id}");
});

it('maps Stripe events to outcomes', function (string $type, array $session, string $outcome) {
    $event = (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->parseWebhook(stripeWebhook(sessionEvent($type, $session)));

    expect($event->outcome)->toBe($outcome)
        ->and($event->checkoutReference)->toBe('cs_test_1')
        ->and($event->id)->toBe('evt_123');
})->with([
    'paid' => ['checkout.session.completed', [], WebhookEvent::SUCCEEDED],
    'completed but unpaid (async)' => ['checkout.session.completed', ['payment_status' => 'unpaid'], WebhookEvent::IGNORED],
    'async succeeded' => ['checkout.session.async_payment_succeeded', [], WebhookEvent::SUCCEEDED],
    'async failed' => ['checkout.session.async_payment_failed', [], WebhookEvent::FAILED],
    'expired' => ['checkout.session.expired', [], WebhookEvent::FAILED],
]);

it('rejects a forged Stripe signature', function () {
    (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->parseWebhook(stripeWebhook(sessionEvent('checkout.session.completed'), 'whsec_wrong'));
})->throws(InvalidWebhookException::class);

it('refunds the payment intent with an idempotency key', function () {
    $http = new RecordingStripeClient(['id' => 're_1', 'object' => 'refund']);
    ApiRequestor::setHttpClient($http);
    $payment = Payment::factory()->create(['gateway' => 'stripe', 'gateway_payment_id' => 'pi_1']);

    (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->refund($payment, 100000);

    expect($http->calls[0]['params'])->toBe(['payment_intent' => 'pi_1', 'amount' => 100000])
        ->and(implode("\n", $http->calls[0]['headers']))->toContain("Idempotency-Key: refund-{$payment->id}-0-100000");
});
