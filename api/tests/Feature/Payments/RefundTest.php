<?php

use App\Enums\OrganizationRole;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Jobs\ProcessRefund;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\Venue;
use App\Notifications\RegistrationUpdated;
use App\Services\Payments\PaymentGateways;
use Illuminate\Support\Facades\Notification;
use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Facades\EgyptPayments;
use Workytip\EgyptPayments\PaymentsManager;

beforeEach(function () {
    Notification::fake();
    $this->organization = Organization::factory()->create();
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()->create(['refund_deadline' => now()->addWeek()]);
    $this->vip = TicketType::factory()->for($this->event)->create(['price' => 500000]);
    $this->host = Registration::factory()->for($this->vip)->create(['access_token' => 'tok']);
    $this->guest = Registration::factory()->for($this->vip)->create(['host_registration_id' => $this->host->id]);
    $this->payment = Payment::factory()->for($this->host)->create(['status' => PaymentStatus::Succeeded, 'amount' => 1000000, 'currency' => 'EGP']);
    // Paid through the package's fake gateway, so it knows the payment and can refund it
    // (it refuses refunds of unknown payments, or of more than was paid)
    $fake = EgyptPayments::gateway('fake');
    $fake->createCheckout(new CheckoutRequest($this->payment->checkoutReference(), new Money(1000000), new Customer('Host')));
    $paid = $fake->parseWebhook($fake->webhook($this->payment->checkoutReference()));
    $this->payment->update(['gateway_payment_id' => $paid->transactionId]);
    $this->payment->items()->createMany([
        ['registration_id' => $this->host->id, 'amount' => 500000],
        ['registration_id' => $this->guest->id, 'amount' => 500000],
    ]);
    $this->cancelUrl = "/api/v1/registrations/{$this->host->reference}/cancel?token=tok";
});

describe('attendee cancels', function () {
    it('refunds the attendee and their guests before the deadline', function () {
        $this->postJson($this->cancelUrl)
            ->assertOk()
            ->assertJsonPath('message', 'Registration cancelled. A refund of 10,000.00 EGP is on its way.')
            ->assertJsonPath('refund', ['amount' => 1000000, 'currency' => 'EGP']);

        $refund = Refund::sole();
        expect($refund->status)->toBe(RefundStatus::Succeeded)
            ->and($refund->reason)->toBe(Refund::REASON_ATTENDEE_CANCELLED)
            ->and($this->payment->fresh()->status)->toBe(PaymentStatus::Refunded)
            ->and($this->payment->fresh()->refunded_amount)->toBe(1000000);
        Notification::assertSentOnDemand(RegistrationUpdated::class, fn (RegistrationUpdated $n) => $n->refundAmount === 1000000);
    });

    it('keeps the money after the deadline', function () {
        $this->event->update(['refund_deadline' => now()->subMinute()]);

        $this->postJson($this->cancelUrl)
            ->assertOk()
            ->assertJsonPath('message', 'Registration cancelled. The refund deadline has passed, so the payment is not refunded.')
            ->assertJsonPath('refund.amount', 0);

        expect(Refund::count())->toBe(0);
    });

    it('keeps the money when the event has no refund deadline', function () {
        $this->event->update(['refund_deadline' => null]);

        $this->postJson($this->cancelUrl)->assertOk();

        expect(Refund::count())->toBe(0);
    });

    it('says nothing about refunds for free registrations', function () {
        $free = Registration::factory()->for(TicketType::factory()->for($this->event)->state(['price' => 0]))->create(['access_token' => 'free']);

        $this->postJson("/api/v1/registrations/{$free->reference}/cancel?token=free")->assertJsonPath('message', 'Registration cancelled.');
    });
});

describe('organizer refunds', function () {
    beforeEach(function () {
        $this->event->update(['refund_deadline' => null]);
        $this->url = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/registrations/{$this->host->id}/refund";
        $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    });

    it('refunds in full whatever the deadline, and cancels the registration', function () {
        $this->actingAs($this->owner)
            ->postJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('refund.amount', 1000000);

        expect(Refund::sole()->reason)->toBe(Refund::REASON_ORGANIZER)
            ->and(Refund::sole()->requested_by)->toBe($this->owner->id)
            ->and($this->guest->fresh()->status)->toBe(RegistrationStatus::Cancelled);
    });

    it('never refunds the same money twice', function () {
        $this->actingAs($this->owner)->postJson($this->url)->assertOk();

        $this->actingAs($this->owner)
            ->postJson($this->url)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Nothing to refund for this registration.');
    });

    it('is not allowed for staff', function () {
        $this->actingAs(memberOf($this->organization, OrganizationRole::Staff))->postJson($this->url)->assertForbidden();
    });

    it('shows refunds on the event payments', function () {
        $this->actingAs($this->owner)->postJson($this->url);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/payments")
            ->assertJsonPath('data.0.refunds.0.reason', 'organizer')
            ->assertJsonPath('data.0.refunds.0.status', 'succeeded')
            ->assertJsonPath('summary.net', 0);
    });
});

describe('provider errors', function () {
    it('retries, then marks the refund failed and keeps the items reserved', function () {
        $refund = Refund::create(['payment_id' => $this->payment->id, 'amount' => 500000, 'reason' => 'organizer', 'status' => RefundStatus::Pending]);
        $this->payment->items()->where('registration_id', $this->host->id)->update(['refund_id' => $refund->id]);

        $this->payment->update(['gateway' => 'broken']);
        $failing = Mockery::mock(Gateway::class);
        $failing->shouldReceive('refund')->andThrow(new RuntimeException('Provider down'));
        app(PaymentsManager::class)->extend('broken', fn () => $failing);

        $job = new ProcessRefund($refund);
        expect(fn () => $job->handle(app(PaymentGateways::class)))->toThrow(RuntimeException::class);
        $job->failed(new RuntimeException('Provider down'));

        expect($refund->fresh()->status)->toBe(RefundStatus::Failed)
            ->and($refund->fresh()->attempts)->toBe(1)
            ->and($refund->fresh()->last_error)->toBe('Provider down')
            ->and($this->payment->fresh()->refunded_amount)->toBe(0)
            ->and($this->payment->items()->where('refunded', true)->count())->toBe(0);
    });

    it('does nothing when the refund is no longer pending', function () {
        $refund = Refund::create(['payment_id' => $this->payment->id, 'amount' => 500000, 'reason' => 'organizer', 'status' => RefundStatus::Succeeded]);
        $this->payment->update(['gateway' => 'broken']);
        $untouched = Mockery::mock(Gateway::class);
        $untouched->shouldNotReceive('refund');
        app(PaymentsManager::class)->extend('broken', fn () => $untouched);

        (new ProcessRefund($refund))->handle(app(PaymentGateways::class));
    });
});

it('requires the refund deadline to be before the event starts', function () {
    $owner = memberOf($this->organization, OrganizationRole::Owner);

    $this->actingAs($owner)
        ->patchJson("/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}", ['refundDeadline' => $this->event->starts_at->addDay()->toIso8601String()])
        ->assertUnprocessable()
        ->assertJsonPath('errors.refundDeadline.0', 'The refund deadline must be before the event starts.');
});
