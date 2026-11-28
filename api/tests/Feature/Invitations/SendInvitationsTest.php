<?php

use App\Enums\InvitationStatus;
use App\Enums\OrganizationRole;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\TicketType;
use App\Models\Venue;
use App\Notifications\InvitationSent;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()->inviteOnly()->create();
    $this->graduate = TicketType::factory()->for($this->event)->create(['name' => 'Graduate', 'price' => 0]);
    $this->guest = TicketType::factory()->for($this->event)->create(['name' => 'Guest', 'price' => 0]);
    $this->url = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/invitations";
});

function invitationsPayload(array $overrides = []): array
{
    return array_merge([
        'ticketTypeId' => test()->graduate->id,
        'guestTicketTypeId' => test()->guest->id,
        'guestAllowance' => 2,
        'invitations' => [
            ['email' => 'ahmed@example.com', 'name' => 'Ahmed Ali'],
            ['email' => 'nour@example.com', 'name' => 'Nour Samir', 'guestAllowance' => 4],
        ],
    ], $overrides);
}

it('sends a batch of invitations and emails each invitee', function () {
    $this->actingAs($this->owner)
        ->postJson($this->url, invitationsPayload())
        ->assertCreated()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.status', 'pending')
        ->assertJsonPath('data.0.guestAllowance', 2)
        ->assertJsonPath('data.1.guestAllowance', 4)
        ->assertJsonPath('data.0.guestTicketTypeId', $this->guest->id)
        ->assertJsonPath('data.0.expiresAt', $this->event->starts_at->toIso8601String())
        ->assertJsonPath('skipped', []);

    Notification::assertSentOnDemandTimes(InvitationSent::class, 2);
});

it('skips emails repeated in the request or already invited, and reports them', function () {
    Invitation::factory()->for($this->graduate)->create(['email' => 'ahmed@example.com']);

    $this->actingAs($this->owner)
        ->postJson($this->url, invitationsPayload(['invitations' => [
            ['email' => 'AHMED@example.com'],
            ['email' => 'nour@example.com'],
            ['email' => 'Nour@example.com'],
        ]]))
        ->assertCreated()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('skipped', [
            ['email' => 'ahmed@example.com', 'reason' => 'Already has a live invitation for this event.'],
            ['email' => 'nour@example.com', 'reason' => 'Repeated in this request.'],
        ]);
});

it('can invite again after a decline', function () {
    Invitation::factory()->for($this->graduate)->status(InvitationStatus::Declined)->create(['email' => 'ahmed@example.com']);

    $this->actingAs($this->owner)
        ->postJson($this->url, invitationsPayload(['invitations' => [['email' => 'ahmed@example.com']]]))
        ->assertJsonCount(1, 'data');
});

it('requires a published event', function () {
    $this->event->update(['status' => 'draft']);

    $this->actingAs($this->owner)
        ->postJson($this->url, invitationsPayload())
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Publish the event before sending invitations.');
});

it('validates ticket types and the deadline', function (array $overrides, string $field) {
    $this->actingAs($this->owner)
        ->postJson($this->url, invitationsPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'ticket type of another event' => [fn () => ['ticketTypeId' => TicketType::factory()->create()->id], 'ticketTypeId'],
    'deadline after the start' => [fn () => ['expiresAt' => test()->event->starts_at->addDay()->toIso8601String()], 'expiresAt'],
    'too many guests' => [['guestAllowance' => 11], 'guestAllowance'],
    'invalid email' => [['invitations' => [['email' => 'not-an-email']]], 'invitations.0.email'],
]);

it('is for owners and managers only', function () {
    $staff = memberOf($this->organization, OrganizationRole::Staff);

    $this->actingAs($staff)->postJson($this->url, invitationsPayload())->assertForbidden();
    $this->actingAs($staff)->getJson($this->url)->assertForbidden();
});

describe('organizer list', function () {
    it('filters by status and returns a summary', function () {
        Invitation::factory()->for($this->graduate)->count(2)->create();
        Invitation::factory()->for($this->graduate)->expired()->create();
        Invitation::factory()->for($this->graduate)->status(InvitationStatus::Declined)->create();

        $this->actingAs($this->owner)
            ->getJson("{$this->url}?status=expired")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'expired')
            ->assertJsonPath('summary', ['pending' => 2, 'accepted' => 0, 'declined' => 1, 'revoked' => 0, 'expired' => 1]);
    });

    it('resends with a new link and the old one stops working', function () {
        $invitation = Invitation::factory()->for($this->graduate)->withToken('old-token')->create();

        $this->actingAs($this->owner)->postJson("{$this->url}/{$invitation->id}/resend")->assertOk();

        $this->getJson('/api/v1/invitations/old-token')->assertNotFound();
        Notification::assertSentOnDemand(InvitationSent::class, function (InvitationSent $n) {
            return $this->getJson('/api/v1/invitations/'.$n->token)->isOk();
        });
    });

    it('revokes a pending invitation and hides its link', function () {
        $invitation = Invitation::factory()->for($this->graduate)->withToken('tok')->create();

        $this->actingAs($this->owner)->postJson("{$this->url}/{$invitation->id}/revoke")->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->getJson('/api/v1/invitations/tok')->assertNotFound();
    });

    it('refuses to revoke an answered invitation', function () {
        $invitation = Invitation::factory()->for($this->graduate)->status(InvitationStatus::Accepted)->create();

        $this->actingAs($this->owner)
            ->postJson("{$this->url}/{$invitation->id}/revoke")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only pending invitations can be revoked.');
    });
});
