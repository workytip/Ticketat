<?php

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Registration;
use App\Models\TicketType;
use App\Notifications\RegistrationUpdated;
use App\Services\Payments\Gateways\FakeGateway;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    $this->event = Event::factory()->published()->create();
    $this->vip = TicketType::factory()->for($this->event)->create(['name' => 'VIP', 'price' => 500000, 'capacity' => 5]);
    $this->guestType = TicketType::factory()->for($this->event)->create(['name' => 'Guest', 'price' => 100000, 'capacity' => 5]);
    $this->host = Registration::factory()->for($this->vip)->status(RegistrationStatus::AwaitingPayment)->create(['access_token' => 'tok']);
    $this->guest = Registration::factory()->for($this->guestType)->status(RegistrationStatus::AwaitingPayment)->create(['host_registration_id' => $this->host->id]);
    $this->url = "/api/v1/registrations/{$this->host->reference}/checkout?token=tok";
});

function payFake(string $reference, string $outcome = 'pay'): TestResponse
{
    return test()->postJson("/api/v1/fake-gateway/{$reference}/{$outcome}");
}

describe('checkout', function () {
    it('charges the attendee and their guests the server-side price', function () {
        $this->postJson($this->url, ['amount' => 1])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.gateway', 'fake')
            ->assertJsonPath('data.amount', 600000)
            ->assertJsonPath('data.refundedAmount', 0)
            ->assertJsonPath('data.currency', 'EGP')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.checkoutUrl', fn ($url) => str_contains($url, '/api/v1/fake-gateway/fake_'));
    });

    it('extends the hold until the checkout page expires', function () {
        $this->freezeTime();

        $this->postJson($this->url)->assertCreated();

        expect($this->host->fresh()->expires_at->toIso8601String())->toBe(now()->addMinutes(30)->toIso8601String());
    });

    it('returns the same open checkout when called twice', function () {
        $first = $this->postJson($this->url)->json('data.id');

        $this->postJson($this->url)->assertJsonPath('data.id', $first);
        expect(Payment::withoutGlobalScopes()->count())->toBe(1);
    });

    it('refuses when nothing is waiting for payment', function () {
        Registration::withoutGlobalScopes()->update(['status' => RegistrationStatus::Confirmed, 'expires_at' => null]);

        $this->postJson($this->url)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Nothing is waiting for payment on this registration.');
    });

    it('refuses a gateway that is not configured', function () {
        $this->postJson($this->url, ['gateway' => 'stripe'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.gateway.0', 'This payment method is not available.');
    });

    it('returns 404 with a wrong token', function () {
        $this->postJson("/api/v1/registrations/{$this->host->reference}/checkout?token=no")->assertNotFound();
    });
});

describe('webhooks', function () {
    beforeEach(function () {
        $this->reference = $this->postJson($this->url)->json('data.checkoutUrl');
        $this->reference = basename($this->reference);
    });

    it('confirms every covered registration when the payment succeeds', function () {
        payFake($this->reference)->assertOk()->assertJsonPath('data.payment', 'succeeded');

        expect($this->host->fresh()->status)->toBe(RegistrationStatus::Confirmed)
            ->and($this->guest->fresh()->status)->toBe(RegistrationStatus::Confirmed)
            ->and($this->host->fresh()->expires_at)->toBeNull();
        Notification::assertSentOnDemandTimes(RegistrationUpdated::class, 2);
    });

    it('keeps the hold when the payment fails, so the attendee can retry', function () {
        payFake($this->reference, 'fail')->assertJsonPath('data.payment', 'failed');

        expect($this->host->fresh()->status)->toBe(RegistrationStatus::AwaitingPayment);
        $this->postJson($this->url)->assertCreated()->assertJsonPath('data.status', 'pending');
    });

    it('processes the same webhook only once', function () {
        $webhook = FakeGateway::webhook($this->reference, 'payment.succeeded');
        $send = fn () => $this->call('POST', '/api/v1/webhooks/fake', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $webhook['signature'],
        ], content: $webhook['body']);

        $send()->assertOk()->assertJsonPath('result', 'processed');
        $send()->assertOk()->assertJsonPath('result', 'duplicate');

        expect(PaymentEvent::count())->toBe(1);
        Notification::assertSentOnDemandTimes(RegistrationUpdated::class, 2);
    });

    it('rejects a webhook with a bad signature', function () {
        $webhook = FakeGateway::webhook($this->reference, 'payment.succeeded');

        $this->call('POST', '/api/v1/webhooks/fake', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => 'forged',
        ], content: $webhook['body'])->assertStatus(400);

        expect($this->host->fresh()->status)->toBe(RegistrationStatus::AwaitingPayment);
    });

    it('answers 404 for gateways that are not enabled', function () {
        $this->postJson('/api/v1/webhooks/stripe')->assertNotFound();
    });

    it('confirms a late payment when the spot is still free', function () {
        $this->travel(31)->minutes();

        payFake($this->reference);

        expect($this->host->fresh()->status)->toBe(RegistrationStatus::Confirmed);
    });

    it('refunds the part whose spot was taken during a late payment', function () {
        $this->travel(31)->minutes();
        Registration::factory()->for($this->guestType)->count(5)->create(); // guest type now full

        payFake($this->reference);

        $payment = Payment::withoutGlobalScopes()->sole();
        expect($payment->status)->toBe(PaymentStatus::PartiallyRefunded)
            ->and($payment->refunded_amount)->toBe(100000)
            ->and($this->host->fresh()->status)->toBe(RegistrationStatus::Confirmed)
            ->and($this->guest->fresh()->status)->toBe(RegistrationStatus::AwaitingPayment);
    });

    it('refunds everything when the registrations were cancelled meanwhile', function () {
        $this->postJson("/api/v1/registrations/{$this->host->reference}/cancel?token=tok")->assertOk();

        payFake($this->reference);

        $payment = Payment::withoutGlobalScopes()->sole();
        expect($payment->status)->toBe(PaymentStatus::Refunded)
            ->and($payment->refunded_amount)->toBe(600000);
    });

    it('ignores a second success for a payment that already succeeded', function () {
        payFake($this->reference)->assertJsonPath('data.result', 'processed');

        payFake($this->reference)->assertJsonPath('data.result', 'ignored');
        Notification::assertSentOnDemandTimes(RegistrationUpdated::class, 2);
    });

    it('lists the attendee payments', function () {
        payFake($this->reference);

        $this->getJson("/api/v1/registrations/{$this->host->reference}/payments?token=tok")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'succeeded')
            ->assertJsonMissingPath('data.0.checkoutUrl');
    });
});
