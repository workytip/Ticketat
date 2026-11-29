<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatingMode;
use App\Events\SeatsChanged;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use App\Models\TicketType;
use Illuminate\Support\Facades\Event as EventBus;

beforeEach(function () {
    EventBus::fake([SeatsChanged::class]);
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->venue = venueWithSeats($this->organization);
    $this->vip = $this->venue->sections->firstWhere('name', 'VIP');
    $this->event = Event::factory()->for($this->venue)->published()->create(['seating_mode' => SeatingMode::Assigned]);
    $this->vipType = TicketType::factory()->for($this->event)->create(['name' => 'VIP Guest', 'price' => 0]);
    $this->vipType->sections()->sync([$this->vip->id]);
    $this->minister = Registration::factory()->for($this->vipType)->create(['name' => 'Dr. Ahmed Sami']);
    $this->base = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}";
    $this->a1 = $this->vip->seats()->get()->firstWhere('label', 'A1')->id;
});

it('places a guest and shows who sits where', function () {
    $this->actingAs($this->owner)
        ->putJson("{$this->base}/seat-assignments", ['assignments' => [['registrationId' => $this->minister->id, 'seatId' => $this->a1]]])
        ->assertOk()
        ->assertJsonPath('data.sections.0.rows.0.seats.0.occupant.name', 'Dr. Ahmed Sami')
        ->assertJsonPath('data.unassigned', []);

    $this->actingAs($this->owner)
        ->getJson("{$this->base}/registrations")
        ->assertJsonPath('data.0.seat', 'VIP · A1');
});

it('lists people still without a seat', function () {
    $this->actingAs($this->owner)
        ->getJson("{$this->base}/seat-map")
        ->assertOk()
        ->assertJsonPath('data.seatingMode', 'assigned')
        ->assertJsonPath('data.unassigned.0.name', 'Dr. Ahmed Sami');
});

it('removes a seat with null', function () {
    $this->actingAs($this->owner)->putJson("{$this->base}/seat-assignments", ['assignments' => [['registrationId' => $this->minister->id, 'seatId' => $this->a1]]]);

    $this->actingAs($this->owner)
        ->putJson("{$this->base}/seat-assignments", ['assignments' => [['registrationId' => $this->minister->id, 'seatId' => null]]])
        ->assertOk()
        ->assertJsonPath('data.unassigned.0.name', 'Dr. Ahmed Sami');
});

it('only accepts registrations of this event', function () {
    $other = Registration::factory()->create();

    $this->actingAs($this->owner)
        ->putJson("{$this->base}/seat-assignments", ['assignments' => [['registrationId' => $other->id, 'seatId' => $this->a1]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['assignments.0.registrationId']);
});

it('refuses open seating events', function () {
    $this->event->update(['seating_mode' => SeatingMode::Open]);

    $this->actingAs($this->owner)
        ->putJson("{$this->base}/seat-assignments", ['assignments' => [['registrationId' => $this->minister->id, 'seatId' => $this->a1]]])
        ->assertUnprocessable();
});

it('lets staff see the map but not assign', function () {
    $staff = memberOf($this->organization, OrganizationRole::Staff);

    $this->actingAs($staff)->getJson("{$this->base}/seat-map")->assertOk();
    $this->actingAs($staff)
        ->putJson("{$this->base}/seat-assignments", ['assignments' => [['registrationId' => $this->minister->id, 'seatId' => $this->a1]]])
        ->assertForbidden();
});
