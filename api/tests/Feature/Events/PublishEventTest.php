<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatingMode;
use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketType;
use App\Models\Venue;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->venue = Venue::factory()->for($this->organization)->create();
});

function publishUrl(Event $event): string
{
    return "/api/v1/organizations/{$event->organization->slug}/events/{$event->id}/publish";
}

it('publishes a ready event', function () {
    $event = Event::factory()->for($this->venue)->create();
    TicketType::factory()->for($event)->create();

    $this->actingAs($this->owner)
        ->postJson(publishUrl($event))
        ->assertOk()
        ->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.publishedAt', fn ($value) => $value !== null);
});

it('lists every missing requirement', function () {
    $event = Event::factory()->for($this->venue)->create([
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDay(),
    ]);

    $this->actingAs($this->owner)
        ->postJson(publishUrl($event))
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'The event cannot be published yet.',
            'reasons' => ['Add at least one ticket type.', 'The start time has already passed.'],
        ]);
});

it('requires sections for every ticket type of a seated event', function () {
    $event = Event::factory()->for($this->venue)->create(['seating_mode' => SeatingMode::AttendeeChoice]);
    TicketType::factory()->for($event)->create(['name' => 'Student']);

    $this->actingAs($this->owner)
        ->postJson(publishUrl($event))
        ->assertUnprocessable()
        ->assertJsonPath('reasons.0', 'Ticket type "Student" needs at least one section because the event uses seats.');
});

it('is harmless to publish twice', function () {
    $event = Event::factory()->for($this->venue)->published()->create(['published_at' => now()->subDay()]);

    $this->actingAs($this->owner)->postJson(publishUrl($event))->assertOk();

    expect($event->fresh()->published_at->isYesterday())->toBeTrue();
});

it('forbids staff from publishing', function () {
    $event = Event::factory()->for($this->venue)->create();

    $this->actingAs(memberOf($this->organization, OrganizationRole::Staff))
        ->postJson(publishUrl($event))
        ->assertForbidden();
});
