<?php

use App\Enums\OrganizationRole;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\Venue;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()->create();
    $this->press = TicketType::factory()->for($this->event)->create(['name' => 'Press', 'price' => 0, 'requires_approval' => true]);
    $this->student = TicketType::factory()->for($this->event)->create(['name' => 'Student', 'price' => 40000, 'requires_approval' => true]);
    $this->url = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/registrations";
});

describe('attendee list', function () {
    it('lists and filters registrations for every member', function () {
        Registration::factory()->for($this->press)->status(RegistrationStatus::PendingApproval)->create(['name' => 'Mona Kamal']);
        Registration::factory()->for($this->student)->create();

        $staff = memberOf($this->organization, OrganizationRole::Staff);

        $this->actingAs($staff)->getJson($this->url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        $this->actingAs($staff)->getJson("{$this->url}?status=pending_approval")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mona Kamal');
        $this->actingAs($staff)->getJson("{$this->url}?search=Mona")->assertJsonCount(1, 'data');
        $this->actingAs($staff)->getJson("{$this->url}?ticketTypeId={$this->student->id}")->assertJsonCount(1, 'data');
    });

    it('returns 404 for another organization\'s event', function () {
        $other = Event::factory()->published()->create();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/organizations/{$this->organization->slug}/events/{$other->id}/registrations")
            ->assertNotFound();
    });
});

describe('decisions', function () {
    it('confirms a free registration on approval', function () {
        $registration = Registration::factory()->for($this->press)->status(RegistrationStatus::PendingApproval)->create();

        $this->actingAs($this->owner)
            ->postJson("{$this->url}/{$registration->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.decidedAt', fn ($v) => $v !== null);

        Notification::assertSentOnDemandTimes(RegistrationUpdated::class, 1);
    });

    it('gives an approved paid registration 48 hours to pay', function () {
        $this->freezeTime();
        $registration = Registration::factory()->for($this->student)->status(RegistrationStatus::PendingApproval)->create();

        $this->actingAs($this->owner)
            ->postJson("{$this->url}/{$registration->id}/approve")
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonPath('data.expiresAt', now()->addHours(48)->toIso8601String());
    });

    it('rejects with a reason', function () {
        $registration = Registration::factory()->for($this->press)->status(RegistrationStatus::PendingApproval)->create();

        $this->actingAs($this->owner)
            ->postJson("{$this->url}/{$registration->id}/reject", ['reason' => 'Press accreditation missing.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejectionReason', 'Press accreditation missing.');
    });

    it('refuses to approve a registration that is not pending', function () {
        $registration = Registration::factory()->for($this->press)->create();

        $this->actingAs($this->owner)
            ->postJson("{$this->url}/{$registration->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'A confirmed registration cannot become confirmed.');
    });

    it('forbids staff from deciding', function () {
        $registration = Registration::factory()->for($this->press)->status(RegistrationStatus::PendingApproval)->create();

        $this->actingAs(memberOf($this->organization, OrganizationRole::Staff))
            ->postJson("{$this->url}/{$registration->id}/approve")
            ->assertForbidden();
    });

    it('returns 404 for a registration of another event', function () {
        $other = Registration::factory()->for(TicketType::factory()->for(Event::factory()->for($this->event->venue)))->status(RegistrationStatus::PendingApproval)->create();

        $this->actingAs($this->owner)->postJson("{$this->url}/{$other->id}/approve")->assertNotFound();
    });
});
