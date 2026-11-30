<?php

use App\Enums\OrganizationRole;
use App\Enums\RegistrationStatus;
use App\Enums\SeatingMode;
use App\Models\Event;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Registration;
use App\Models\TicketType;
use App\Services\Integration\Buses\InMemoryBus;
use App\Services\Integration\EventBus;
use App\Services\Integration\Outbox;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->venue = venueWithSeats($this->organization); // VIP: 1x5, Hall: 2x10
    $this->event = Event::factory()->for($this->venue)->published()
        ->create(['seating_mode' => SeatingMode::Assigned, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(4)]);
    $this->ticketType = TicketType::factory()->for($this->event)->create(['name' => 'Graduate', 'price' => 0, 'capacity' => 10]);
    $this->ticketType->sections()->sync([$this->venue->sections->firstWhere('name', 'VIP')->id]);
    $this->orgUrl = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}";
    OutboxEvent::query()->delete(); // only what each test does
});

/** @return list<array<string, mixed>> payloads of the recorded events of one type */
function recorded(string $type): array
{
    return OutboxEvent::where('type', $type)->orderBy('id')->pluck('payload')->all();
}

function register(string $name = 'Ahmed Ali'): Registration
{
    test()->postJson('/api/v1/events/'.test()->event->slug.'/registrations', ['ticketTypeId' => test()->ticketType->id, 'name' => $name, 'email' => fake()->unique()->safeEmail(), 'company' => 'Faculty of Engineering'])->assertCreated();

    return Registration::withoutGlobalScopes()->latest('id')->first();
}

describe('recording', function () {
    it('records a new registration with what the door needs, and no contact details', function () {
        $registration = register();

        expect(recorded(Outbox::REGISTRATION_CHANGED))->toBe([[
            'registrationId' => $registration->id,
            'reference' => $registration->reference,
            'eventId' => $this->event->id,
            'organizationId' => $this->organization->id,
            'status' => 'confirmed',
            'name' => 'Ahmed Ali',
            'company' => 'Faculty of Engineering',
            'ticketType' => 'Graduate',
            'seat' => null,
            'guestOf' => null,
        ]]);
    });

    it('records the seat when the organizer seats someone', function () {
        $registration = register();
        $seat = $this->venue->sections->firstWhere('name', 'VIP')->seats()->get()->firstWhere('label', 'A2');

        $this->actingAs($this->owner)->putJson("{$this->orgUrl}/seat-assignments", ['assignments' => [['registrationId' => $registration->id, 'seatId' => $seat->id]]])->assertOk();

        expect(collect(recorded(Outbox::REGISTRATION_CHANGED))->last())->toMatchArray(['reference' => $registration->reference, 'seat' => 'VIP · A2']);
    });

    it('records a cancellation with the seat released', function () {
        $registration = register();
        $seat = $this->venue->sections->firstWhere('name', 'VIP')->seats()->get()->firstWhere('label', 'A1');
        $this->actingAs($this->owner)->putJson("{$this->orgUrl}/seat-assignments", ['assignments' => [['registrationId' => $registration->id, 'seatId' => $seat->id]]]);

        $registration->moveTo(RegistrationStatus::Cancelled, ['cancelled_at' => now()]);

        expect(collect(recorded(Outbox::REGISTRATION_CHANGED))->last())->toMatchArray(['status' => 'cancelled', 'seat' => null]);
    });

    it('records nothing for changes other services do not see', function () {
        $registration = register();
        OutboxEvent::query()->delete();

        $registration->forceFill(['phone' => '+20100000000'])->save();

        expect(OutboxEvent::count())->toBe(0);
    });

    it('records nothing when the change is rolled back', function () {
        $first = register('First');
        $second = register('Second');
        $seat = $this->venue->sections->firstWhere('name', 'VIP')->seats()->get()->firstWhere('label', 'A1');
        $this->actingAs($this->owner)->putJson("{$this->orgUrl}/seat-assignments", ['assignments' => [['registrationId' => $first->id, 'seatId' => $seat->id]]]);
        OutboxEvent::query()->delete();

        // Same seat for someone else: 409, the whole transaction is rolled back
        $this->actingAs($this->owner)->putJson("{$this->orgUrl}/seat-assignments", ['assignments' => [['registrationId' => $second->id, 'seatId' => $seat->id]]])->assertConflict();

        expect(OutboxEvent::count())->toBe(0);
    });

    it('records event changes with the check-in window', function () {
        config(['badges.check_in_opens_minutes_before' => 120]);

        $this->actingAs($this->owner)->patchJson($this->orgUrl, ['title' => 'Graduation Ceremony'])->assertOk();
        $this->actingAs($this->owner)->patchJson($this->orgUrl, ['description' => 'Not shared with other services'])->assertOk();

        $events = recorded(Outbox::EVENT_CHANGED);
        expect($events)->toHaveCount(1)
            ->and($events[0])->toMatchArray([
                'eventId' => $this->event->id,
                'title' => 'Graduation Ceremony',
                'status' => 'published',
                'checkInOpensAt' => $this->event->starts_at->copy()->subHours(2)->toIso8601String(),
                'checkInClosesAt' => $this->event->ends_at->toIso8601String(),
            ]);
    });
});

describe('relay', function () {
    it('publishes in order, as broker-independent envelopes, once', function () {
        $first = register('First');
        $second = register('Second');
        $bus = app(EventBus::class);

        $this->artisan('outbox:relay --once')->assertSuccessful();
        $this->artisan('outbox:relay --once')->assertSuccessful();

        expect($bus)->toBeInstanceOf(InMemoryBus::class)
            ->and($bus->published)->toHaveCount(2)
            ->and(array_column(array_column($bus->published, 'payload'), 'reference'))->toBe([$first->reference, $second->reference])
            ->and($bus->published[0])->toHaveKeys(['id', 'type', 'version', 'sequence', 'occurredAt', 'payload'])
            ->and($bus->published[0]['sequence'])->toBeLessThan($bus->published[1]['sequence'])
            ->and(OutboxEvent::whereNull('published_at')->count())->toBe(0);
    });

    it('stops at a failing event and keeps the order for the next attempt', function () {
        $first = register('First');
        register('Second');
        $flaky = new class implements EventBus
        {
            public array $published = [];

            public bool $down = true;

            public function publish(array $envelope): void
            {
                if ($this->down && $envelope['payload']['name'] === 'Second') {
                    throw new RuntimeException('Broker unavailable');
                }
                $this->published[] = $envelope['payload']['name'];
            }
        };
        app()->instance(EventBus::class, $flaky);

        $this->artisan('outbox:relay --once')->assertFailed();

        expect($flaky->published)->toBe(['First'])
            ->and(OutboxEvent::whereNull('published_at')->sole())->attempts->toBe(1)
            ->last_error->toBe('Broker unavailable');

        $flaky->down = false;
        $this->artisan('outbox:relay --once')->assertSuccessful();

        expect($flaky->published)->toBe(['First', 'Second'])
            ->and(OutboxEvent::whereNull('published_at')->count())->toBe(0);
    });
});

it('records a snapshot so a late consumer can catch up', function () {
    register('First');
    register('Second');
    OutboxEvent::query()->delete();

    $this->artisan('outbox:snapshot', ['--event' => $this->event->id])->assertSuccessful();

    expect(recorded(Outbox::EVENT_CHANGED))->toHaveCount(1)
        ->and(array_column(recorded(Outbox::REGISTRATION_CHANGED), 'name'))->toBe(['First', 'Second']);
});

it('deletes published events after the configured days, never unpublished ones', function () {
    register('Old');
    register('Waiting');
    OutboxEvent::orderBy('id')->first()->forceFill(['published_at' => now()->subDays(8)])->save();

    $this->artisan('model:prune', ['--model' => [OutboxEvent::class]])->assertSuccessful();

    expect(OutboxEvent::count())->toBe(1)
        ->and(OutboxEvent::sole()->payload['name'])->toBe('Waiting');
});
