<?php

use App\Enums\OrganizationRole;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Venue;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->venue = Venue::factory()->for($this->organization)->create();
    $this->url = "/api/v1/organizations/{$this->organization->slug}/events";
});

function eventPayload(array $overrides = []): array
{
    return array_merge([
        'venueId' => test()->venue->id,
        'title' => 'Cairo Tech Summit',
        'accessMode' => 'public',
        'seatingMode' => 'open',
        'startsAt' => now()->addMonth()->setTime(19, 0)->format('Y-m-d\TH:i:s').'+02:00',
        'endsAt' => now()->addMonth()->setTime(23, 0)->format('Y-m-d\TH:i:s').'+02:00',
    ], $overrides);
}

describe('create', function () {
    it('creates a draft with defaults', function () {
        $this->actingAs($this->owner)
            ->postJson($this->url, eventPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.slug', 'cairo-tech-summit')
            ->assertJsonPath('data.currency', 'EGP')
            ->assertJsonPath('data.timezone', 'Africa/Cairo')
            ->assertJsonPath('data.venue.id', $this->venue->id);
    });

    it('stores times in UTC without shifting them', function () {
        $startsAt = now()->addMonth()->setTime(19, 0)->format('Y-m-d');

        $this->actingAs($this->owner)
            ->postJson($this->url, eventPayload(['startsAt' => "{$startsAt}T19:00:00+02:00", 'endsAt' => "{$startsAt}T23:00:00+02:00"]))
            ->assertJsonPath('data.startsAt', "{$startsAt}T17:00:00+00:00");

        expect(Event::withoutGlobalScopes()->sole()->getRawOriginal('starts_at'))->toBe("{$startsAt} 17:00:00");
    });

    it('rejects a venue of another organization', function () {
        $otherVenue = Venue::factory()->create();

        $this->actingAs($this->owner)
            ->postJson($this->url, eventPayload(['venueId' => $otherVenue->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['venueId']);
    });

    it('validates times and modes', function (array $overrides, string $field) {
        $this->actingAs($this->owner)
            ->postJson($this->url, eventPayload($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        'start in the past' => [['startsAt' => '2020-01-01T10:00:00+02:00'], 'startsAt'],
        'end before start' => [['endsAt' => now()->addDay()->toIso8601String()], 'endsAt'],
        'unknown access mode' => [['accessMode' => 'vip_only'], 'accessMode'],
        'unknown seating mode' => [['seatingMode' => 'standing'], 'seatingMode'],
        'unsupported currency' => [['currency' => 'BTC'], 'currency'],
        'invalid timezone' => [['timezone' => 'Mars/Base'], 'timezone'],
    ]);
});

describe('permissions and isolation', function () {
    it('lets staff view but not create', function () {
        Event::factory()->for($this->venue)->create();
        $staff = memberOf($this->organization, OrganizationRole::Staff);

        $this->actingAs($staff)->getJson($this->url)->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($staff)->postJson($this->url, eventPayload())->assertForbidden();
    });

    it('returns 404 for another organization\'s event', function () {
        $other = Event::factory()->create();

        $this->actingAs($this->owner)->getJson("{$this->url}/{$other->id}")->assertNotFound();
    });
});

describe('update', function () {
    it('locks the venue, modes and currency once published', function (string $field, mixed $value) {
        $event = Event::factory()->for($this->venue)->published()->create();

        $this->actingAs($this->owner)
            ->patchJson("{$this->url}/{$event->id}", [$field => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        ['seatingMode', 'assigned'],
        ['accessMode', 'invite_only'],
        ['currency', 'USD'],
    ]);

    it('still allows the title and times after publishing', function () {
        $event = Event::factory()->for($this->venue)->published()->create();

        $this->actingAs($this->owner)
            ->patchJson("{$this->url}/{$event->id}", ['title' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Renamed');
    });

    it('checks the end against the saved start when only the end is sent', function () {
        $event = Event::factory()->for($this->venue)->create();

        $this->actingAs($this->owner)
            ->patchJson("{$this->url}/{$event->id}", ['endsAt' => $event->starts_at->subHour()->toIso8601String()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['endsAt']);
    });
});

describe('delete', function () {
    it('deletes drafts', function () {
        $event = Event::factory()->for($this->venue)->create();

        $this->actingAs($this->owner)->deleteJson("{$this->url}/{$event->id}")->assertOk();
    });

    it('refuses to delete published events', function () {
        $event = Event::factory()->for($this->venue)->published()->create();

        $this->actingAs($this->owner)
            ->deleteJson("{$this->url}/{$event->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Published events cannot be deleted.');
    });

    it('refuses to delete a venue that has events', function () {
        Event::factory()->for($this->venue)->create();

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/organizations/{$this->organization->slug}/venues/{$this->venue->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The venue has events and cannot be deleted.');
    });
});
