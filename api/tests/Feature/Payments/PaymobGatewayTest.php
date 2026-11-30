<?php

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\TicketType;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Workytip\EgyptPayments\Gateways\Paymob\PaymobSignature;

/**
 * Paymob through workytip/laravel-egypt-payments, end to end in Ticketat: checkout request,
 * signed callback, confirmation. The gateway itself is tested in the package; these tests
 * check Ticketat wires it correctly.
 */
beforeEach(function () {
    Notification::fake();
    config([
        'payments.default' => 'paymob',
        'egypt-payments.gateways.paymob' => ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'hmac_secret' => 'hmac_secret', 'integration_ids' => '4097558', 'base_url' => 'https://accept.paymob.com'],
    ]);
});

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

it('signs callbacks exactly like the official documentation sample (guards the package)', function () {
    expect(PaymobSignature::transactionString(paymobSampleTransaction()))
        ->toBe('1000002024-06-13T11:33:44.592345EGPfalsefalse1920364654097558truefalsefalsefalsetruefalse217503754302852false2346MasterCardcardtrue');
});

it('opens a Paymob checkout with our reference and the webhook URL', function () {
    Http::fake(['accept.paymob.com/v1/intention/' => Http::response(['id' => 'pi_x', 'client_secret' => 'egy_csk_test_123', 'intention_order_id' => 217503754])]);
    $type = TicketType::factory()->for(Event::factory()->published())->create(['price' => 500000]);
    $registration = Registration::factory()->for($type)->status(RegistrationStatus::AwaitingPayment)->create(['access_token' => 'tok', 'name' => 'Sara Ali']);

    $this->postJson("/api/v1/registrations/{$registration->reference}/checkout?token=tok")
        ->assertCreated()
        ->assertJsonPath('data.gateway', 'paymob')
        ->assertJsonPath('data.checkoutUrl', 'https://accept.paymob.com/unifiedcheckout/?publicKey=pk_test&clientSecret=egy_csk_test_123');

    $payment = Payment::withoutGlobalScopes()->sole();
    expect($payment->gateway_reference)->toBe('217503754');
    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Token sk_test')
        && $request['amount'] === 500000
        && $request['special_reference'] === "ticketat-payment-{$payment->id}"
        && $request['billing_data']['first_name'] === 'Sara'
        && str_ends_with($request['notification_url'], '/api/v1/webhooks/paymob'));
});

it('confirms the registration from a real callback request, once', function () {
    $registration = Registration::factory()->status(RegistrationStatus::AwaitingPayment)->create();
    $payment = Payment::factory()->for($registration)->create(['gateway' => 'paymob', 'gateway_reference' => '217503754', 'amount' => 100000, 'currency' => 'EGP']);
    $payment->items()->create(['registration_id' => $registration->id, 'amount' => 100000]);
    $obj = paymobSampleTransaction(['order' => ['merchant_order_id' => $payment->checkoutReference()]]);
    $send = fn (array $obj, ?string $hmac = null) => $this->call('POST', '/api/v1/webhooks/paymob?hmac='.($hmac ?? PaymobSignature::sign($obj, 'hmac_secret')), server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode(['type' => 'TRANSACTION', 'obj' => $obj]));

    $send($obj)->assertOk()->assertJsonPath('result', 'processed');
    $send($obj)->assertOk()->assertJsonPath('result', 'duplicate');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->fresh()->gateway_payment_id)->toBe('192036465')
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed);
});

it('rejects a forged callback and ignores one for another amount', function () {
    $registration = Registration::factory()->status(RegistrationStatus::AwaitingPayment)->create();
    $payment = Payment::factory()->for($registration)->create(['gateway' => 'paymob', 'gateway_reference' => '217503754', 'amount' => 100000, 'currency' => 'EGP']);
    $payment->items()->create(['registration_id' => $registration->id, 'amount' => 100000]);
    $obj = paymobSampleTransaction(['order' => ['merchant_order_id' => $payment->checkoutReference()]]);
    $send = fn (array $obj, string $hmac) => $this->call('POST', "/api/v1/webhooks/paymob?hmac={$hmac}", server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['type' => 'TRANSACTION', 'obj' => $obj]));

    $send($obj, 'forged')->assertStatus(400);
    // Correctly signed, but for 1 piastre: the signature proves the sender, not the amount we asked for
    $cheap = [...$obj, 'amount_cents' => 1];
    $send($cheap, PaymobSignature::sign($cheap, 'hmac_secret'))->assertOk()->assertJsonPath('result', 'ignored');

    expect($registration->fresh()->status)->toBe(RegistrationStatus::AwaitingPayment);
});

it('finds the payment by the signed Paymob order id, so a changed reference cannot confirm another payment', function () {
    // The victim: a payment awaiting confirmation
    $victim = Registration::factory()->status(RegistrationStatus::AwaitingPayment)->create();
    $victimPayment = Payment::factory()->for($victim)->create(['gateway' => 'paymob', 'gateway_reference' => '999999', 'amount' => 100000, 'currency' => 'EGP']);
    $victimPayment->items()->create(['registration_id' => $victim->id, 'amount' => 100000]);
    // The attacker's own real callback, for their own Paymob order 217503754 (same amount),
    // with merchant_order_id changed to the victim's reference: the HMAC stays valid
    $obj = paymobSampleTransaction(['order' => ['merchant_order_id' => $victimPayment->checkoutReference()]]);

    $this->call('POST', '/api/v1/webhooks/paymob?hmac='.PaymobSignature::sign($obj, 'hmac_secret'), server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode(['type' => 'TRANSACTION', 'obj' => $obj]))
        ->assertOk()
        ->assertJsonPath('result', 'ignored');

    expect($victimPayment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($victim->fresh()->status)->toBe(RegistrationStatus::AwaitingPayment);
});
