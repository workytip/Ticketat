<?php

use App\Enums\RegistrationStatus;
use App\Enums\SeatingMode;
use App\Events\SeatsChanged;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use App\Models\SeatAssignment;
use App\Models\Section;
use App\Models\TicketType;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    EventBus::fake([SeatsChanged::class]);

    $organization = Organization::factory()->create();
    $this->venue = venueWithSeats($organization); // VIP: 1x5, Hall: 2x10
    $this->vip = $this->venue->sections->firstWhere('name', 'VIP');
    $this->hall = $this->venue->sections->firstWhere('name', 'Hall');
    $this->event = Event::factory()->for($this->venue)->published()->create(['seating_mode' => SeatingMode::AttendeeChoice]);

    $this->graduate = TicketType::factory()->for($this->event)->create(['name' => 'Graduate', 'price' => 0]);
    $this->graduate->sections()->sync([$this->vip->id]);
    $this->guestType = TicketType::factory()->for($this->event)->create(['name' => 'Guest', 'price' => 0]);
    $this->guestType->sections()->sync([$this->hall->id]);

    $this->host = Registration::factory()->for($this->graduate)->create(['access_token' => 'tok']);
    $this->guest = Registration::factory()->for($this->guestType)->create(['host_registration_id' => $this->host->id]);
    $this->url = "/api/v1/registrations/{$this->host->reference}/seats?token=tok";
});

function seat(Section $section, string $label): int
{
    return $section->seats()->get()->firstWhere('label', $label)->id;
}

it('shows the people and only the sections they may sit in', function () {
    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.eventId', $this->event->id)
        ->assertJsonPath('data.canChoose', true)
        ->assertJsonCount(2, 'data.people')
        ->assertJsonPath('data.people.0.seat', null)
        ->assertJsonPath('data.people.0.sectionIds', [$this->vip->id])
        ->assertJsonPath('data.people.1.sectionIds', [$this->hall->id])
        ->assertJsonCount(2, 'data.sections')
        ->assertJsonPath('data.sections.0.rows.0.seats.0.label', 'A1')
        ->assertJsonPath('data.sections.0.rows.0.seats.0.taken', false);
});

it('seats the attendee and their guest and broadcasts the taken seats', function () {
    $a1 = seat($this->vip, 'A1');
    $b3 = seat($this->hall, 'B3');

    $this->putJson($this->url, ['assignments' => [
        ['reference' => $this->host->reference, 'seatId' => $a1],
        ['reference' => $this->guest->reference, 'seatId' => $b3],
    ]])
        ->assertOk()
        ->assertJsonPath('data.people.0.seat.label', 'A1')
        ->assertJsonPath('data.people.1.seat.section', 'Hall');

    EventBus::assertDispatched(SeatsChanged::class, fn (SeatsChanged $e) => $e->eventId === $this->event->id
        && $e->taken === [$a1, $b3] && $e->released === []);
});

it('moves a seat and broadcasts both changes', function () {
    $this->putJson($this->url, ['assignments' => [['reference' => $this->host->reference, 'seatId' => seat($this->vip, 'A1')]]]);
    $this->putJson($this->url, ['assignments' => [['reference' => $this->host->reference, 'seatId' => seat($this->vip, 'A2')]]])->assertOk();

    EventBus::assertDispatched(SeatsChanged::class, fn (SeatsChanged $e) => $e->taken === [seat($this->vip, 'A2')] && $e->released === [seat($this->vip, 'A1')]);
    expect(SeatAssignment::count())->toBe(1);
});

it('returns 409 when the seat is already taken, and changes nothing', function () {
    $other = Registration::factory()->for($this->graduate)->create();
    SeatAssignment::create(['event_id' => $this->event->id, 'seat_id' => seat($this->vip, 'A1'), 'registration_id' => $other->id]);

    $this->putJson($this->url, ['assignments' => [
        ['reference' => $this->guest->reference, 'seatId' => seat($this->hall, 'A1')],
        ['reference' => $this->host->reference, 'seatId' => seat($this->vip, 'A1')],
    ]])
        ->assertStatus(409)
        ->assertJsonPath('message', 'One of the seats was just taken by someone else. Refresh the map and choose again.');

    expect(SeatAssignment::count())->toBe(1);
});

it('rejects seats outside the sections of the ticket type', function () {
    $this->putJson($this->url, ['assignments' => [['reference' => $this->guest->reference, 'seatId' => seat($this->vip, 'A1')]]])
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['assignments.0.seatId' => ['Seat A1 is not in a section allowed for this ticket type.']]);
});

it('rejects registrations that are not the attendee\'s', function () {
    $stranger = Registration::factory()->for($this->graduate)->create();

    $this->putJson($this->url, ['assignments' => [['reference' => $stranger->reference, 'seatId' => seat($this->vip, 'A1')]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['assignments.0.reference']);
});

it('rejects the same seat twice in one request', function () {
    $this->putJson($this->url, ['assignments' => [
        ['reference' => $this->host->reference, 'seatId' => seat($this->hall, 'A1')],
        ['reference' => $this->guest->reference, 'seatId' => seat($this->hall, 'A1')],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['assignments']);
});

it('refuses when the organizer assigns the seats', function () {
    $this->event->update(['seating_mode' => SeatingMode::Assigned]);

    $this->putJson($this->url, ['assignments' => [['reference' => $this->host->reference, 'seatId' => seat($this->vip, 'A1')]]])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Seats for this event are not chosen this way.');
});

it('refuses registrations waiting for approval', function () {
    $this->host->update(['status' => RegistrationStatus::PendingApproval]);

    $this->putJson($this->url, ['assignments' => [['reference' => $this->host->reference, 'seatId' => seat($this->vip, 'A1')]]])
        ->assertUnprocessable();
});

it('returns 404 without the right token', function () {
    $this->getJson("/api/v1/registrations/{$this->host->reference}/seats?token=wrong")->assertNotFound();
});

it('frees the seats when the attendee cancels, and broadcasts it', function () {
    $a1 = seat($this->vip, 'A1');
    $this->putJson($this->url, ['assignments' => [
        ['reference' => $this->host->reference, 'seatId' => $a1],
        ['reference' => $this->guest->reference, 'seatId' => seat($this->hall, 'A1')],
    ]]);

    $this->postJson("/api/v1/registrations/{$this->host->reference}/cancel?token=tok")->assertOk();

    expect(SeatAssignment::count())->toBe(0);
    EventBus::assertDispatched(SeatsChanged::class, fn (SeatsChanged $e) => $e->released === [$a1]);
});

it('frees the seat of an unpaid registration when it expires', function () {
    $paid = Registration::factory()->for($this->graduate)->status(RegistrationStatus::AwaitingPayment)->create(['expires_at' => now()->subMinute()]);
    SeatAssignment::create(['event_id' => $this->event->id, 'seat_id' => seat($this->vip, 'A5'), 'registration_id' => $paid->id]);

    $this->artisan('registrations:expire')->assertSuccessful();

    expect(SeatAssignment::count())->toBe(0);
});

it('broadcasts seat ids only, on the public seat channel', function () {
    $event = new SeatsChanged(42, taken: [1, 2], released: [3]);

    expect($event->broadcastOn()->name)->toBe('events.42.seats')
        ->and($event->broadcastAs())->toBe('seats.changed')
        ->and($event->broadcastWith())->toBe(['taken' => [1, 2], 'released' => [3]]);
});
