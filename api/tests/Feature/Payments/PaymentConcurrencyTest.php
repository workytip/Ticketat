<?php

use App\Actions\Registration\CancelRegistration;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\InvalidRegistrationTransitionException;
use App\Models\Event;
use App\Models\Payment;
use App\Models\PaymentItem;
use App\Models\Refund;
use App\Models\Registration;
use App\Models\TicketType;
use App\Services\RefundService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Facades\EgyptPayments;

/**
 * Races between two requests. A test runs one request at a time, so each race is
 * reproduced the way the second request experiences it: with a copy of the data read
 * *before* the first request changed it. (The real parallel runs are in the PR: 20 requests
 * at once against a real server.)
 */
beforeEach(function () {
    Notification::fake();
    $this->event = Event::factory()->published()->create(['refund_deadline' => now()->addWeek()]);
    $this->type = TicketType::factory()->for($this->event)->create(['price' => 50000]);
    $this->registration = Registration::factory()->for($this->type)->create(['access_token' => 'tok']);
    $this->payment = Payment::factory()->for($this->registration)->create(['status' => PaymentStatus::Succeeded, 'amount' => 50000, 'currency' => 'EGP']);
    $this->payment->items()->create(['registration_id' => $this->registration->id, 'amount' => 50000]);
    // Known to the fake gateway, so refunds can go through it
    $fake = EgyptPayments::gateway('fake');
    $fake->createCheckout(new CheckoutRequest($this->payment->checkoutReference(), new Money(50000), new Customer('A')));
    $this->payment->update(['gateway_payment_id' => $fake->parseWebhook($fake->webhook($this->payment->checkoutReference()))->transactionId]);
});

it('cancels once when two requests cancel the same registration', function () {
    $secondRequestsCopy = Registration::withoutGlobalScopes()->find($this->registration->id); // read before the first cancel

    app(CancelRegistration::class)->handle($this->registration);

    // The second request still believes it is confirmed; the locked re-read refuses it
    expect($secondRequestsCopy->status)->toBe(RegistrationStatus::Confirmed)
        ->and(fn () => $secondRequestsCopy->moveTo(RegistrationStatus::Cancelled))->toThrow(InvalidRegistrationTransitionException::class)
        ->and(Refund::count())->toBe(1);
});

it('refunds items once when two requests refund the same items', function () {
    $items = PaymentItem::all(); // read by both requests before either refunded

    app(RefundService::class)->refundItems($items, Refund::REASON_ORGANIZER);
    $second = app(RefundService::class)->refundItems($items, Refund::REASON_ORGANIZER);

    expect($second)->toBeEmpty()
        ->and(Refund::count())->toBe(1)
        ->and(Refund::sole()->amount)->toBe(50000)
        ->and($this->payment->fresh()->refunded_amount)->toBe(50000);
});

it('flags a second successful charge for an already paid payment', function () {
    Log::spy();
    $this->payment->update(['gateway' => 'fake', 'status' => PaymentStatus::Pending]);
    $fake = EgyptPayments::gateway('fake');
    $this->postJson("/api/v1/fake-gateway/{$this->payment->checkoutReference()}/pay")->assertJsonPath('data.result', 'processed');
    // The same payment charged again, under another transaction id
    $this->payment->update(['gateway_payment_id' => 'txn_first_charge']);

    $this->postJson("/api/v1/fake-gateway/{$this->payment->checkoutReference()}/pay")->assertJsonPath('data.result', 'ignored');

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'Second successful charge')
        && $context['payment'] === $this->payment->id && $context['second_transaction'] !== 'txn_first_charge');
});
