<?php

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->ticketType = TicketType::factory()->for(Event::factory()->published())->create(['price' => 0, 'capacity' => 1]);
    $this->registration = Registration::factory()->for($this->ticketType)->create(['access_token' => 'secret-token']);
    $this->url = "/api/v1/registrations/{$this->registration->reference}";
});

it('shows the registration with the management token', function () {
    $this->getJson("{$this->url}?token=secret-token")
        ->assertOk()
        ->assertJsonPath('data.reference', $this->registration->reference)
        ->assertJsonPath('data.event.seatingMode', $this->ticketType->event->seating_mode->value)
        ->assertJsonMissingPath('data.manageToken');
});

it('returns 404 without the right token', function (string $query) {
    $this->getJson($this->url.$query)->assertNotFound();
})->with(['', '?token=wrong']);

it('shows it to the account that created it, but not to others', function () {
    $owner = User::factory()->create();
    $this->registration->update(['user_id' => $owner->id]);

    $this->actingAs($owner, 'sanctum')->getJson($this->url)->assertOk();
    $this->actingAs(User::factory()->create(), 'sanctum')->getJson($this->url)->assertNotFound();
});

it('cancels and frees the spot', function () {
    $register = fn () => $this->postJson("/api/v1/events/{$this->ticketType->event->slug}/registrations", [
        'ticketTypeId' => $this->ticketType->id, 'name' => 'Omar', 'email' => 'omar@example.com',
    ]);
    $register()->assertStatus(409);

    $this->postJson("{$this->url}/cancel?token=secret-token")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('message', 'Registration cancelled.');

    $register()->assertCreated();
});

it('refuses to cancel twice', function () {
    $this->registration->update(['status' => RegistrationStatus::Cancelled]);

    $this->postJson("{$this->url}/cancel?token=secret-token")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A cancelled registration cannot become cancelled.');
});
