<?php

use App\Enums\OrganizationRole;
use App\Enums\PaymentStatus;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\Venue;

it('shows the payments and the money summary to owners and managers only', function () {
    $organization = Organization::factory()->create();
    $event = Event::factory()->for(Venue::factory()->for($organization))->published()->create();
    $registration = Registration::factory()->for(TicketType::factory()->for($event))->create();
    Payment::factory()->for($registration)->create(['status' => PaymentStatus::Succeeded, 'amount' => 500000]);
    Payment::factory()->for($registration)->create(['status' => PaymentStatus::PartiallyRefunded, 'amount' => 600000, 'refunded_amount' => 100000]);
    Payment::factory()->for($registration)->create(['status' => PaymentStatus::Failed, 'amount' => 999]);
    $url = "/api/v1/organizations/{$organization->slug}/events/{$event->id}/payments";

    $this->actingAs(memberOf($organization, OrganizationRole::Manager))
        ->getJson($url)
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('summary', ['currency' => 'EGP', 'collected' => 1100000, 'refunded' => 100000, 'net' => 1000000, 'payments' => 2]);

    $this->actingAs(memberOf($organization, OrganizationRole::Staff))->getJson($url)->assertForbidden();
});
