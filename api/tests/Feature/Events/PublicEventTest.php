<?php

use App\Models\Event;
use App\Models\TicketType;
use App\Models\Venue;

beforeEach(function () {
    $this->listed = Event::factory()->published()->create(['title' => 'Cairo Tech Summit', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11)]);
    TicketType::factory()->for($this->listed)->create(['name' => 'Attendee']);
});

it('lists published public upcoming events of every organization, without signing in', function () {
    $otherOrganizationEvent = Event::factory()->published()->create(['starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(21)]);
    Event::factory()->create();                                   // draft
    Event::factory()->published()->inviteOnly()->create();        // invite only
    Event::factory()->published()->create(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]); // ended

    $this->getJson('/api/v1/events')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.slug', $this->listed->slug)
        ->assertJsonPath('data.1.slug', $otherOrganizationEvent->slug)
        ->assertJsonPath('data.0.organizer.name', $this->listed->organization->name)
        ->assertJsonPath('data.0.ticketTypes.0.name', 'Attendee')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonMissingPath('data.0.status');
});

it('filters by search and city', function () {
    $alex = Venue::factory()->create(['city' => 'Alexandria']);
    Event::factory()->for($alex)->published()->create(['title' => 'Alex Graduation 2026']);

    $this->getJson('/api/v1/events?city=Alexandria')->assertJsonCount(1, 'data')->assertJsonPath('data.0.venue.city', 'Alexandria');
    $this->getJson('/api/v1/events?search=Tech')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Cairo Tech Summit');
});

it('paginates', function () {
    Event::factory()->published()->count(3)->create();

    $this->getJson('/api/v1/events?perPage=2')
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.perPage', 2)
        ->assertJsonPath('meta.lastPage', 2)
        ->assertJsonPath('meta.total', 4)
        ->assertJsonMissingPath('meta.per_page');
});

it('shows a public event by slug with its sections', function () {
    $this->getJson("/api/v1/events/{$this->listed->slug}")
        ->assertOk()
        ->assertJsonPath('data.title', 'Cairo Tech Summit')
        ->assertJsonStructure(['data' => ['venue' => ['sections'], 'ticketTypes']]);
});

it('hides drafts and invite-only events', function (string $state) {
    $event = Event::factory()->{$state}()->create();

    $this->getJson("/api/v1/events/{$event->slug}")->assertNotFound()->assertExactJson(['message' => 'Not found.']);
})->with(['inviteOnly', 'draft']);
