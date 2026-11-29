<?php

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Payment\InvalidWebhookException;
use App\Models\Payment;
use App\Models\Registration;
use App\Services\Payments\CheckoutLine;
use App\Services\Payments\Gateways\PaymobGateway;
use App\Services\Payments\WebhookEvent;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/**
 * Values of the sample transaction in Paymob's "HMAC Transaction Callback" docs.
 */
function paymobSampleTransaction(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => 192036465, 'pending' => false, 'amount_cents' => 100000, 'success' => true,
        'is_auth' => false, 'is_capture' => false, 'is_standalone_payment' => true, 'is_voided' => false,
        'is_refunded' => false, 'is_3d_secure' => true, 'integration_id' => 4097558, 'has_parent_transaction' => false,
        'order' => ['id' => 217503754], 'created_at' => '2024-06-13T11:33:44.592345', 'currency' => 'EGP',
        'error_occured' => false, 'owner' => 302852,
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
    ], $overrides);
}

function paymob(): PaymobGateway
{
    return new PaymobGateway('sk_test', 'pk_test', 'hmac_secret', [4097558], 'https://accept.paymob.com');
}

function paymobCallback(array $obj, ?string $hmac = null): Request
{
    $hmac ??= PaymobGateway::sign($obj, 'hmac_secret');

    return Request::create('/?hmac='.$hmac, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['type' => 'TRANSACTION', 'obj' => $obj]));
}

it('concatenates the fields exactly like the official documentation sample', function () {
    expect(PaymobGateway::hmacString(paymobSampleTransaction()))
        ->toBe('1000002024-06-13T11:33:44.592345EGPfalsefalse1920364654097558truefalsefalsefalsetruefalse217503754302852false2346MasterCardcardtrue');
});

it('maps a signed callback to an outcome', function (array $overrides, string $outcome) {
    $event = paymob()->parseWebhook(paymobCallback(paymobSampleTransaction($overrides)));

    expect($event->outcome)->toBe($outcome)
        ->and($event->checkoutReference)->toBe('217503754')
        ->and($event->gatewayPaymentId)->toBe('192036465');
})->with([
    'paid' => [[], WebhookEvent::SUCCEEDED],
    'declined' => [['success' => false], WebhookEvent::FAILED],
    'still pending' => [['pending' => true, 'success' => false], WebhookEvent::IGNORED],
    'refund notification' => [['is_refunded' => true], WebhookEvent::IGNORED],
]);

it('rejects a callback with a wrong hmac', function () {
    paymob()->parseWebhook(paymobCallback(paymobSampleTransaction(), 'forged'));
})->throws(InvalidWebhookException::class);

it('rejects a callback whose amount was tampered with', function () {
    $obj = paymobSampleTransaction();
    $hmac = PaymobGateway::sign($obj, 'hmac_secret');

    paymob()->parseWebhook(paymobCallback([...$obj, 'amount_cents' => 1], $hmac));
})->throws(InvalidWebhookException::class);

it('creates an intention and builds the unified checkout url', function () {
    Http::fake(['accept.paymob.com/v1/intention/' => Http::response(['id' => 'pi_x', 'client_secret' => 'egy_csk_test_123', 'intention_order_id' => 217503754])]);
    $payment = Payment::factory()->create(['gateway' => 'paymob', 'amount' => 500000]);

    $session = paymob()->createCheckout($payment, [new CheckoutLine('Summit · VIP · Sara Ali', 500000)]);

    expect($session->reference)->toBe('217503754')
        ->and($session->url)->toBe('https://accept.paymob.com/unifiedcheckout/?publicKey=pk_test&clientSecret=egy_csk_test_123');

    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Token sk_test')
        && $request['amount'] === 500000
        && $request['currency'] === 'EGP'
        && $request['payment_methods'] === [4097558]
        && $request['special_reference'] === "ticketat-payment-{$payment->id}"
        && str_ends_with($request['notification_url'], '/api/v1/webhooks/paymob'));
});

it('refunds by transaction id in cents', function () {
    Http::fake(['accept.paymob.com/api/acceptance/void_refund/refund' => Http::response(['id' => 1])]);
    $payment = Payment::factory()->create(['gateway' => 'paymob', 'gateway_payment_id' => '192036465']);

    paymob()->refund($payment, 100000, 'refund-1');

    Http::assertSent(fn (HttpRequest $request) => $request['transaction_id'] === '192036465' && $request['amount_cents'] === 100000);
});

it('confirms the registration from a real callback request', function () {
    Notification::fake();
    config(['payments.gateways.paymob' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'hmac_secret', 'integration_ids' => '4097558', 'base_url' => 'https://accept.paymob.com']]);
    $registration = Registration::factory()->status(RegistrationStatus::AwaitingPayment)->create();
    $payment = Payment::factory()->for($registration)->create(['gateway' => 'paymob', 'gateway_reference' => '217503754', 'amount' => 100000]);
    $payment->items()->create(['registration_id' => $registration->id, 'amount' => 100000]);
    $obj = paymobSampleTransaction();

    $this->call('POST', '/api/v1/webhooks/paymob?hmac='.PaymobGateway::sign($obj, 'hmac_secret'), server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode(['type' => 'TRANSACTION', 'obj' => $obj]))
        ->assertOk()
        ->assertJsonPath('result', 'processed');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->fresh()->gateway_payment_id)->toBe('192036465')
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed);
});
