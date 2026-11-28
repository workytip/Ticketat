<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatingMode;
use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketType;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->venue = venueWithSeats($this->organization);
    $this->vip = $this->venue->sections->firstWhere('name', 'VIP');
    $this->hall = $this->venue->sections->firstWhere('name', 'Hall');
});

function ticketTypesUrl(Event $event): string
{
    return "/api/v1/organizations/{$event->organization->slug}/events/{$event->id}/ticket-types";
}

describe('open seating', function () {
    beforeEach(fn () => $this->event = Event::factory()->for($this->venue)->create(['seating_mode' => SeatingMode::Open]));

    it('creates a ticket type with capacity only', function () {
        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'Attendee', 'price' => 150000, 'capacity' => 400])
            ->assertCreated()
            ->assertJsonPath('data.price', 150000)
            ->assertJsonPath('data.isFree', false)
            ->assertJsonPath('data.requiresApproval', false)
            ->assertJsonPath('data.sectionIds', []);
    });

    it('marks price 0 as free', function () {
        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'Press', 'price' => 0, 'capacity' => 20, 'requiresApproval' => true])
            ->assertJsonPath('data.isFree', true)
            ->assertJsonPath('data.requiresApproval', true);
    });

    it('does not accept sections', function () {
        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'X', 'price' => 0, 'capacity' => 1, 'sectionIds' => [$this->hall->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sectionIds']);
    });

    it('keeps names unique within the event', function () {
        TicketType::factory()->for($this->event)->create(['name' => 'VIP']);

        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'VIP', 'price' => 0, 'capacity' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });
});

describe('seated events', function () {
    beforeEach(fn () => $this->event = Event::factory()->for($this->venue)->create(['seating_mode' => SeatingMode::Assigned]));

    it('requires sections', function () {
        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'VIP', 'price' => 500000, 'capacity' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sectionIds']);
    });

    it('links the allowed sections', function () {
        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'VIP', 'price' => 500000, 'capacity' => 5, 'sectionIds' => [$this->vip->id]])
            ->assertCreated()
            ->assertJsonPath('data.sectionIds', [$this->vip->id]);
    });

    it('rejects sections of another venue', function () {
        $otherSection = venueWithSeats($this->organization)->sections->first();

        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'VIP', 'price' => 0, 'capacity' => 1, 'sectionIds' => [$otherSection->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sectionIds.0']);
    });

    it('rejects more capacity than seats', function () {
        $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'VIP', 'price' => 0, 'capacity' => 6, 'sectionIds' => [$this->vip->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.capacity.0', 'The capacity (6) is more than the seats in the selected sections (5).');
    });

    it('checks capacity against the saved sections on update', function () {
        $id = $this->actingAs($this->owner)
            ->postJson(ticketTypesUrl($this->event), ['name' => 'VIP', 'price' => 0, 'capacity' => 5, 'sectionIds' => [$this->vip->id]])
            ->json('data.id');

        $this->actingAs($this->owner)
            ->patchJson(ticketTypesUrl($this->event)."/{$id}", ['capacity' => 10])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['capacity']);

        $this->actingAs($this->owner)
            ->patchJson(ticketTypesUrl($this->event)."/{$id}", ['capacity' => 25, 'sectionIds' => [$this->vip->id, $this->hall->id]])
            ->assertOk()
            ->assertJsonPath('data.capacity', 25);
    });
});

it('returns 404 for a ticket type of another event', function () {
    $event = Event::factory()->for($this->venue)->create();
    $otherTicketType = TicketType::factory()->for(Event::factory()->for($this->venue))->create();

    $this->actingAs($this->owner)
        ->patchJson(ticketTypesUrl($event)."/{$otherTicketType->id}", ['name' => 'X'])
        ->assertNotFound();
});

it('forbids staff from managing ticket types', function () {
    $event = Event::factory()->for($this->venue)->create();

    $this->actingAs(memberOf($this->organization, OrganizationRole::Staff))
        ->postJson(ticketTypesUrl($event), ['name' => 'X', 'price' => 0, 'capacity' => 1])
        ->assertForbidden();
});
