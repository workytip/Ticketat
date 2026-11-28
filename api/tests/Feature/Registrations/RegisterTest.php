<?php

use App\Exceptions\Registration\SoldOutException;
use App\Models\Event;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\User;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->event = Event::factory()->published()->create();
    $this->free = TicketType::factory()->for($this->event)->create(['name' => 'Attendee', 'price' => 0, 'capacity' => 2]);
    $this->paid = TicketType::factory()->for($this->event)->create(['name' => 'VIP', 'price' => 500000, 'capacity' => 10]);
    $this->approval = TicketType::factory()->for($this->event)->create(['name' => 'Press', 'price' => 0, 'requires_approval' => true]);
    $this->url = "/api/v1/events/{$this->event->slug}/registrations";
});

function attendee(TicketType $ticketType, array $overrides = []): array
{
    return array_merge([
        'ticketTypeId' => $ticketType->id,
        'name' => 'Sara Ali',
        'email' => 'sara@example.com',
        'company' => 'Vodafone Egypt',
        'jobTitle' => 'Backend Engineer',
    ], $overrides);
}

it('confirms a free registration right away and emails the attendee', function () {
    $this->postJson($this->url, attendee($this->free))
        ->assertCreated()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.attendee.jobTitle', 'Backend Engineer')
        ->assertJsonPath('data.ticketType.currency', 'EGP')
        ->assertJsonPath('data.reference', fn ($ref) => preg_match('/^TK-[2-9A-HJKMNP-Z]{8}$/', $ref) === 1)
        ->assertJsonPath('data.manageToken', fn ($token) => strlen($token) === 40);

    $registration = Registration::withoutGlobalScopes()->sole();
    expect($registration->organization_id)->toBe($this->event->organization_id)
        ->and($registration->user_id)->toBeNull();

    Notification::assertSentOnDemand(RegistrationUpdated::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'sara@example.com');
});

it('holds a paid spot while the attendee pays', function () {
    $this->freezeTime();

    $this->postJson($this->url, attendee($this->paid))
        ->assertCreated()
        ->assertJsonPath('data.status', 'awaiting_payment')
        ->assertJsonPath('data.expiresAt', now()->addMinutes(15)->toIso8601String());
});

it('waits for approval when the ticket type requires it', function () {
    $this->postJson($this->url, attendee($this->approval))->assertJsonPath('data.status', 'pending_approval');
});

it('links the registration to the signed-in account', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson($this->url, attendee($this->free))->assertCreated();

    $this->actingAs($user, 'sanctum')->getJson('/api/v1/me/registrations')->assertJsonCount(1, 'data');
});

it('rejects a second active registration with the same email, in any case', function () {
    $this->postJson($this->url, attendee($this->free))->assertCreated();

    $this->postJson($this->url, attendee($this->paid, ['email' => 'SARA@example.com']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This email already has an active registration for this event.');
});

it('refuses when the ticket type is sold out', function () {
    Registration::factory()->for($this->free)->count(2)->create();

    $this->postJson($this->url, attendee($this->free))
        ->assertStatus(409)
        ->assertJsonPath('message', 'No spots are left for this ticket type.');
});

it('frees spots of unpaid registrations past their payment window', function () {
    $paidOnlyOne = TicketType::factory()->for($this->event)->create(['name' => 'Gala', 'price' => 100, 'capacity' => 1]);
    $this->postJson($this->url, attendee($paidOnlyOne))->assertCreated();

    $this->travel(16)->minutes();

    $this->postJson($this->url, attendee($paidOnlyOne, ['email' => 'omar@example.com']))->assertCreated();
});

it('validates the ticket type belongs to the event', function () {
    $otherTicketType = TicketType::factory()->create();

    $this->postJson($this->url, attendee($otherTicketType))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ticketTypeId']);
});

it('returns 404 for drafts and invite-only events', function (string $state) {
    $event = Event::factory()->{$state}()->create();

    $this->postJson("/api/v1/events/{$event->slug}/registrations", attendee($this->free))->assertNotFound();
})->with(['draft', 'inviteOnly']);

it('closes registration once the event has started', function () {
    $this->event->update(['starts_at' => now()->subHour()]);

    $this->postJson($this->url, attendee($this->free))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The event has started, so registration and cancellation are closed.');
});

it('does not report business-rule errors to the error log', function () {
    Exceptions::fake();
    Registration::factory()->for($this->free)->count(2)->create();

    $this->postJson($this->url, attendee($this->free))->assertStatus(409);

    Exceptions::assertNotReported(SoldOutException::class);
});
