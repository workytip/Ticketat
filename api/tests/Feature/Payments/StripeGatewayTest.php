<?php

use App\Services\Payments\StripeGateway;
use Illuminate\Http\Request;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Item;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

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
        'data' => ['object' => array_merge(['id' => 'cs_test_1', 'object' => 'checkout.session', 'payment_status' => 'paid', 'payment_intent' => 'pi_1', 'client_reference_id' => 'ticketat-payment-5', 'amount_total' => 500000, 'currency' => 'egp'], $session)],
    ];
}

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('creates a Checkout Session with server-side line items', function () {
    $http = new RecordingStripeClient(['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);
    ApiRequestor::setHttpClient($http);

    $checkout = (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->createCheckout(new CheckoutRequest(
        reference: 'ticketat-payment-5',
        money: new Money(500000),
        customer: new Customer('Sara'),
        items: [new Item('Summit · VIP · Sara', 500000)],
        returnUrl: 'https://app.test/paid',
    ));

    expect($checkout->gatewayReference)->toBe('cs_test_1')
        ->and($checkout->url)->toBe('https://checkout.stripe.com/c/pay/cs_test_1')
        ->and($http->calls[0]['url'])->toEndWith('/v1/checkout/sessions')
        ->and($http->calls[0]['params']['line_items'][0]['price_data'])->toBe([
            'currency' => 'egp', 'unit_amount' => 500000, 'product_data' => ['name' => 'Summit · VIP · Sara'],
        ])
        ->and($http->calls[0]['params']['client_reference_id'])->toBe('ticketat-payment-5')
        ->and(implode("\n", $http->calls[0]['headers']))->toContain('Idempotency-Key: checkout-ticketat-payment-5');
});

it('maps Stripe events to payment statuses', function (string $type, array $session, PaymentStatus $status) {
    $event = (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->parseWebhook(stripeWebhook(sessionEvent($type, $session)));

    expect($event->status)->toBe($status)
        ->and($event->reference)->toBe('ticketat-payment-5')
        ->and($event->gatewayReference)->toBe('cs_test_1')
        ->and($event->money)->toEqual(new Money(500000, 'EGP'))
        ->and($event->id)->toBe('evt_123');
})->with([
    'paid' => ['checkout.session.completed', [], PaymentStatus::Succeeded],
    'completed but unpaid (async)' => ['checkout.session.completed', ['payment_status' => 'unpaid'], PaymentStatus::Pending],
    'async succeeded' => ['checkout.session.async_payment_succeeded', [], PaymentStatus::Succeeded],
    'async failed' => ['checkout.session.async_payment_failed', [], PaymentStatus::Failed],
    'expired' => ['checkout.session.expired', [], PaymentStatus::Failed],
]);

it('rejects a forged Stripe signature', function () {
    (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->parseWebhook(stripeWebhook(sessionEvent('checkout.session.completed'), 'whsec_wrong'));
})->throws(InvalidSignatureException::class);

it('refunds the payment intent with an idempotency key', function () {
    $http = new RecordingStripeClient(['id' => 're_1', 'object' => 'refund']);
    ApiRequestor::setHttpClient($http);

    (new StripeGateway(new StripeClient('sk_test_x'), 'whsec_test'))->refund(new RefundRequest('cs_test_1', 'pi_1', new Money(100000), idempotencyKey: 'refund-7'));

    expect($http->calls[0]['params'])->toBe(['payment_intent' => 'pi_1', 'amount' => 100000])
        ->and(implode("\n", $http->calls[0]['headers']))->toContain('Idempotency-Key: refund-7');
});
