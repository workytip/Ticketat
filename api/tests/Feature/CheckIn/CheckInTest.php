<?php

use App\Broadcasting\CheckInChannel;
use App\Enums\OrganizationRole;
use App\Enums\RegistrationStatus;
use App\Events\AttendeeCheckedIn;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\User;
use App\Models\Venue;
use App\Services\BadgeSigner;
use App\Services\Integration\Inbox;
use App\Services\Integration\PermanentEventFailure;
use Illuminate\Support\Facades\Event as EventBus;

beforeEach(function () {
    EventBus::fake([AttendeeCheckedIn::class]);
    $this->organization = Organization::factory()->create();
    $this->staff = memberOf($this->organization, OrganizationRole::Staff);
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()
        ->create(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(5), 'title' => 'Graduation 2026']);
    $this->ticketType = TicketType::factory()->for($this->event)->create(['name' => 'Graduate']);
    $this->registration = Registration::factory()->for($this->ticketType)->create(['name' => 'Ahmed Ali', 'access_token' => 'tok']);
    $this->url = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/check-ins";
});

describe('badges', function () {
    it('gives the attendee and their confirmed guests a signed QR badge', function () {
        Registration::factory()->for($this->ticketType)->create(['host_registration_id' => $this->registration->id, 'name' => 'Mona Ali', 'email' => null]);
        Registration::factory()->for($this->ticketType)->status(RegistrationStatus::Cancelled)->create(['host_registration_id' => $this->registration->id]);

        $response = $this->getJson("/api/v1/registrations/{$this->registration->reference}/badges?token=tok")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Ahmed Ali')
            ->assertJsonPath('data.1.guestOf', 'Ahmed Ali')
            ->assertJsonPath('data.0.event.title', 'Graduation 2026');

        expect($response->json('data.0.qr.svg'))->toContain('<svg')
            ->and(app(BadgeSigner::class)->verify($response->json('data.1.qr.payload'))['reference'])->toBe($response->json('data.1.reference'));
    });

    it('has no badge before the registration is confirmed', function () {
        $this->registration->update(['status' => RegistrationStatus::AwaitingPayment, 'expires_at' => now()->addMinutes(10)]);

        $this->getJson("/api/v1/registrations/{$this->registration->reference}/badges?token=tok")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Badges are available for confirmed registrations only.');
    });

    it('publishes the public key for offline scanners', function () {
        $this->getJson('/api/v1/badges/public-key')
            ->assertOk()
            ->assertJsonPath('data.algorithm', 'Ed25519')
            ->assertJsonPath('data.publicKey', config('badges.public_key'));
    });
});

/**
 * attendee.checked_in as the check-in service publishes it (contracts/check-in-events-v1.json),
 * for this test's registration.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function checkedInEvent(array $changes = []): array
{
    $contract = json_decode(file_get_contents(__DIR__.'/../../../../contracts/check-in-events-v1.json'), true);
    $envelope = collect($contract['examples'])->firstWhere('type', Inbox::ATTENDEE_CHECKED_IN);
    $envelope['payload'] = array_replace($envelope['payload'], [
        'registrationId' => test()->registration->id,
        'reference' => test()->registration->reference,
        'eventId' => test()->event->id,
        'organizationId' => test()->organization->id,
        'scannedBy' => ['type' => 'member', 'id' => (string) test()->staff->id, 'name' => test()->staff->name],
    ], $changes);

    return $envelope;
}

describe('check-ins from the check-in service', function () {
    it('records the contract example and broadcasts it with the totals', function () {
        app(Inbox::class)->handle(checkedInEvent());

        $checkIn = CheckIn::sole();
        expect($checkIn->registration_id)->toBe($this->registration->id)
            ->and($checkIn->gate)->toBe('Gate 2')
            ->and($checkIn->method)->toBe('scan')
            ->and($checkIn->checked_in_by)->toBe($this->staff->id)
            ->and($checkIn->created_at->toIso8601ZuluString('microsecond'))->toBe('2026-12-28T15:42:10.000000Z');

        EventBus::assertDispatched(AttendeeCheckedIn::class, fn (AttendeeCheckedIn $e) => $e->broadcastOn()->name === "presence-check-ins.{$this->event->id}"
            && $e->broadcastWith()['name'] === 'Ahmed Ali'
            && $e->broadcastWith()['totals'] === ['checkedIn' => 1, 'expected' => 1]);
    });

    it('records and broadcasts an event delivered twice only once', function () {
        app(Inbox::class)->handle(checkedInEvent());
        app(Inbox::class)->handle(checkedInEvent());

        expect(CheckIn::count())->toBe(1);
        EventBus::assertDispatchedTimes(AttendeeCheckedIn::class, 1);
    });

    it('names nobody as the scanner when the member was removed since', function () {
        app(Inbox::class)->handle(checkedInEvent(['scannedBy' => ['type' => 'member', 'id' => '999999', 'name' => 'Gone']]));

        expect(CheckIn::sole()->checked_in_by)->toBeNull();
    });

    it('skips check-ins of registrations it does not have, and event types it does not handle', function () {
        app(Inbox::class)->handle(checkedInEvent(['registrationId' => 999999]));
        app(Inbox::class)->handle([...checkedInEvent(), 'type' => 'attendee.waved']);

        expect(CheckIn::count())->toBe(0);
    });

    it('sends unknown versions and incomplete events to the dead letters', function (array $envelope) {
        expect(fn () => app(Inbox::class)->handle($envelope))->toThrow(PermanentEventFailure::class);
    })->with([
        'version 2' => fn () => [...checkedInEvent(), 'version' => 2],
        'no registration' => fn () => checkedInEvent(['registrationId' => null]),
    ]);
});

describe('dashboard', function () {
    it('shows totals, ticket types, gates and the latest entries', function () {
        $vip = TicketType::factory()->for($this->event)->create(['name' => 'VIP']);
        Registration::factory()->for($vip)->create();
        CheckIn::factory()->for($this->registration)->create(['gate' => 'Gate 2', 'checked_in_by' => $this->staff->id]);

        $this->actingAs($this->staff)
            ->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.isOpen', true)
            ->assertJsonPath('data.totals', ['checkedIn' => 1, 'expected' => 2])
            ->assertJsonPath('data.byTicketType', [
                ['name' => 'Graduate', 'expected' => 1, 'checkedIn' => 1],
                ['name' => 'VIP', 'expected' => 1, 'checkedIn' => 0],
            ])
            ->assertJsonPath('data.byGate', ['Gate 2' => 1])
            ->assertJsonPath('data.recent.0.scannedBy', $this->staff->name);
    });

    it('shows check-in time on the attendee list', function () {
        CheckIn::factory()->for($this->registration)->create();

        $this->actingAs($this->staff)
            ->getJson("/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/registrations")
            ->assertJsonPath('data.0.checkedInAt', fn ($v) => $v !== null);
    });
});

describe('live channel', function () {
    it('admits members of the event organization and names them', function () {
        expect(app(CheckInChannel::class)->join($this->staff, $this->event->id))->toBe(['id' => $this->staff->id, 'name' => $this->staff->name]);
    });

    it('refuses everyone else', function () {
        expect(app(CheckInChannel::class)->join(User::factory()->create(), $this->event->id))->toBeFalse()
            ->and(app(CheckInChannel::class)->join($this->staff, 999999))->toBeFalse();
    });
});
