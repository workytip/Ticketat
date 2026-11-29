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
use Illuminate\Support\Facades\Event as EventBus;

beforeEach(function () {
    EventBus::fake([AttendeeCheckedIn::class]);
    $this->organization = Organization::factory()->create();
    $this->staff = memberOf($this->organization, OrganizationRole::Staff);
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()
        ->create(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(5), 'title' => 'Graduation 2026']);
    $this->ticketType = TicketType::factory()->for($this->event)->create(['name' => 'Graduate']);
    $this->registration = Registration::factory()->for($this->ticketType)->create(['name' => 'Ahmed Ali', 'access_token' => 'tok']);
    $this->qr = app(BadgeSigner::class)->sign($this->registration);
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

describe('check-in', function () {
    it('lets a confirmed attendee in by scanning their badge and broadcasts it', function () {
        $this->actingAs($this->staff)
            ->postJson($this->url, ['qr' => $this->qr, 'gate' => 'Gate 2'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Ahmed Ali')
            ->assertJsonPath('data.method', 'scan')
            ->assertJsonPath('data.gate', 'Gate 2')
            ->assertJsonPath('totals', ['checkedIn' => 1, 'expected' => 1]);

        EventBus::assertDispatched(AttendeeCheckedIn::class, fn (AttendeeCheckedIn $e) => $e->broadcastOn()->name === "presence-check-ins.{$this->event->id}"
            && $e->broadcastWith()['name'] === 'Ahmed Ali');
    });

    it('accepts a typed reference when the badge cannot be read', function () {
        $this->actingAs($this->staff)
            ->postJson($this->url, ['reference' => $this->registration->reference])
            ->assertCreated()
            ->assertJsonPath('data.method', 'manual');
    });

    it('tells the gate when and where a badge was already used', function () {
        $this->travelTo(now()->setTime(16, 5));
        $this->event->update(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(5), 'timezone' => 'UTC']);
        $this->actingAs($this->staff)->postJson($this->url, ['qr' => $this->qr, 'gate' => 'Gate 2']);

        $this->actingAs($this->staff)
            ->postJson($this->url, ['qr' => $this->qr, 'gate' => 'Gate 1'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Already checked in at 16:05 (Gate 2).')
            ->assertJsonPath('checkIn.gate', 'Gate 2');

        expect(CheckIn::count())->toBe(1);
    });

    it('rejects forged badges and badges of other events', function () {
        $other = Registration::factory()->create();

        $this->actingAs($this->staff)->postJson($this->url, ['qr' => substr($this->qr, 0, -4).'AAAA'])
            ->assertUnprocessable()->assertJsonPath('message', 'This is not a valid badge. It may be damaged or forged.');

        $this->actingAs($this->staff)->postJson($this->url, ['qr' => app(BadgeSigner::class)->sign($other)])
            ->assertUnprocessable()->assertJsonPath('message', 'This badge is for another event.');
    });

    it('refuses registrations that are no longer confirmed', function () {
        $this->registration->update(['status' => RegistrationStatus::Cancelled]);

        $this->actingAs($this->staff)
            ->postJson($this->url, ['qr' => $this->qr])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This registration is cancelled and cannot enter.');
    });

    it('only opens three hours before the start, until the end', function (int $hoursFromNow) {
        $this->travel($hoursFromNow)->hours();

        $this->actingAs($this->staff)
            ->postJson($this->url, ['qr' => $this->qr])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Check-in is closed for this event.');
    })->with([-3, 6]);

    it('needs exactly one of qr or reference', function () {
        $this->actingAs($this->staff)->postJson($this->url, [])->assertUnprocessable()->assertJsonValidationErrors(['qr', 'reference']);
        $this->actingAs($this->staff)->postJson($this->url, ['qr' => $this->qr, 'reference' => 'TK-X'])->assertUnprocessable()->assertJsonValidationErrors(['qr']);
    });

    it('returns 404 for an unknown reference and for outsiders', function () {
        $this->actingAs($this->staff)->postJson($this->url, ['reference' => 'TK-NOPE'])->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson($this->url, ['qr' => $this->qr])->assertNotFound();
    });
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
