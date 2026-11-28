<?php

use App\Enums\InvitationStatus;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\User;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->event = Event::factory()->published()->inviteOnly()->create(['title' => 'Graduation 2026']);
    $this->graduate = TicketType::factory()->for($this->event)->create(['name' => 'Graduate', 'price' => 0, 'capacity' => 10, 'requires_approval' => true]);
    $this->guest = TicketType::factory()->for($this->event)->create(['name' => 'Guest', 'price' => 0, 'capacity' => 2]);
    $this->invitation = Invitation::factory()->for($this->graduate)->withToken('tok')->create([
        'email' => 'ahmed@example.com', 'name' => 'Ahmed Ali', 'guest_ticket_type_id' => $this->guest->id, 'guest_allowance' => 2,
    ]);
});

it('shows the invitation through the link', function () {
    $this->getJson('/api/v1/invitations/tok')
        ->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.event.title', 'Graduation 2026')
        ->assertJsonPath('data.guestAllowance', 2)
        ->assertJsonPath('data.guestTicketType.name', 'Guest');
});

it('returns 404 for an unknown token', function () {
    $this->getJson('/api/v1/invitations/nope')->assertNotFound();
});

it('creates the invitee and one registration per guest, skipping approval', function () {
    $this->postJson('/api/v1/invitations/tok/accept', [
        'company' => 'Cairo University',
        'guests' => [['name' => 'Mona Ali', 'email' => 'mona@example.com'], ['name' => 'Hassan Ali']],
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.attendee.name', 'Ahmed Ali')
        ->assertJsonPath('data.attendee.email', 'ahmed@example.com')
        ->assertJsonCount(2, 'data.guests')
        ->assertJsonPath('data.guests.1.email', null)
        ->assertJsonPath('data.manageToken', fn ($t) => strlen($t) === 40);

    $host = Registration::withoutGlobalScopes()->whereNull('host_registration_id')->sole();
    expect($host->guests()->pluck('ticket_type_id')->unique()->all())->toBe([$this->guest->id])
        ->and($this->invitation->fresh()->status)->toBe(InvitationStatus::Accepted);

    // The invitee and the guest with an email; the guest without email gets nothing
    Notification::assertSentOnDemandTimes(RegistrationUpdated::class, 2);
});

it('keeps the invited email even if another one is sent', function () {
    $this->postJson('/api/v1/invitations/tok/accept', ['email' => 'someone-else@example.com'])
        ->assertJsonPath('data.attendee.email', 'ahmed@example.com');
});

it('refuses more guests than allowed', function () {
    $this->postJson('/api/v1/invitations/tok/accept', ['guests' => [['name' => 'A'], ['name' => 'B'], ['name' => 'C']]])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This invitation allows up to 2 guest(s).');
});

it('refuses when the guests do not fit, and creates nothing', function () {
    Registration::factory()->for($this->guest)->create();

    $this->postJson('/api/v1/invitations/tok/accept', ['guests' => [['name' => 'A'], ['name' => 'B']]])->assertStatus(409);

    expect(Registration::withoutGlobalScopes()->whereNull('host_registration_id')->where('ticket_type_id', $this->graduate->id)->exists())->toBeFalse()
        ->and($this->invitation->fresh()->status)->toBe(InvitationStatus::Pending);
});

it('counts host and guests together when they share a ticket type', function () {
    $shared = TicketType::factory()->for($this->event)->create(['name' => 'Partner', 'price' => 0, 'capacity' => 2]);
    Invitation::factory()->for($shared)->withToken('shared')->create(['guest_allowance' => 2]);

    $this->postJson('/api/v1/invitations/shared/accept', ['guests' => [['name' => 'A'], ['name' => 'B']]])->assertStatus(409);
    $this->postJson('/api/v1/invitations/shared/accept', ['guests' => [['name' => 'A']]])->assertCreated();
});

it('links the registration to the signed-in account', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/invitations/tok/accept')->assertCreated();

    expect(Registration::withoutGlobalScopes()->sole()->user_id)->toBe($user->id);
});

it('cannot be answered twice, after expiry, or once declined', function (string $setup) {
    match ($setup) {
        'accepted' => $this->postJson('/api/v1/invitations/tok/accept')->assertCreated(),
        'expired' => $this->invitation->update(['expires_at' => now()->subMinute()]),
        'declined' => $this->postJson('/api/v1/invitations/tok/decline')->assertOk()->assertJsonPath('data.status', 'declined'),
    };

    $this->postJson('/api/v1/invitations/tok/accept')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This invitation can no longer be answered.');
})->with(['accepted', 'expired', 'declined']);

it('shows an expired invitation as expired', function () {
    $this->invitation->update(['expires_at' => now()->subMinute()]);

    $this->getJson('/api/v1/invitations/tok')->assertJsonPath('data.status', 'expired');
});

it('refuses when the email already has a registration for the event', function () {
    Registration::factory()->for($this->graduate)->create(['email' => 'ahmed@example.com']);

    $this->postJson('/api/v1/invitations/tok/accept')->assertUnprocessable();
});

it('cancels the guests when the invitee cancels', function () {
    $this->postJson('/api/v1/invitations/tok/accept', ['guests' => [['name' => 'A'], ['name' => 'B']]])->assertCreated();
    $host = Registration::withoutGlobalScopes()->whereNull('host_registration_id')->sole();

    $this->postJson("/api/v1/registrations/{$host->reference}/cancel?token={$host->access_token}")->assertOk();

    expect(Registration::withoutGlobalScopes()->pluck('status')->unique()->all())->toBe([RegistrationStatus::Cancelled]);
});

it('works for invite-only events whose public registration is closed', function () {
    $this->postJson("/api/v1/events/{$this->event->slug}/registrations", [
        'ticketTypeId' => $this->graduate->id, 'name' => 'X', 'email' => 'x@example.com',
    ])->assertNotFound();

    $this->postJson('/api/v1/invitations/tok/accept')->assertCreated();
});
