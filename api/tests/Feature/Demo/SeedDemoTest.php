<?php

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\SeatAssignment;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('builds the demo through the real actions', function () {
    User::factory()->create(['email' => 'owner@example.com']);

    $this->artisan('demo:seed', ['--owner' => 'owner@example.com'])->assertSuccessful();

    $organization = Organization::query()->where('slug', 'ticketat-demo')->firstOrFail();
    $events = Event::withoutGlobalScopes()->where('organization_id', $organization->id)->get();
    $registrations = Registration::withoutGlobalScopes()->whereIn('event_id', $events->pluck('id'));

    expect($events)->toHaveCount(13)
        ->and($events->every(fn (Event $event) => $event->status->value === 'published'))->toBeTrue()
        // Every status shows up somewhere in the demo
        ->and((clone $registrations)->distinct()->pluck('status')->map->value->sort()->values()->all())
        ->toEqual(collect(RegistrationStatus::cases())->map->value->reject(fn ($s) => $s === 'expired')->sort()->values()->all())
        // Paid through the fake gateway's signed webhook, one of them refunded after cancelling
        ->and(Payment::withoutGlobalScopes()->where('status', PaymentStatus::Succeeded)->count())->toBeGreaterThan(10)
        ->and(Payment::withoutGlobalScopes()->where('status', PaymentStatus::Refunded)->count())->toBe(1)
        ->and(SeatAssignment::query()->count())->toBeGreaterThan(80)
        // A full public calendar with crowds, a sold-out workshop and a priced-in-dollars event
        ->and((clone $registrations)->count())->toBeGreaterThan(400)
        ->and(Registration::withoutGlobalScopes()->whereHas('event', fn ($q) => $q->withoutGlobalScopes()->where('title', 'Arabic Calligraphy Workshop'))->count())->toBe(18)
        ->and(Payment::withoutGlobalScopes()->where('currency', 'USD')->where('status', PaymentStatus::Succeeded)->count())->toBe(26);
});

it('creates the owner with a random password when the account does not exist', function () {
    $this->artisan('demo:seed', ['--owner' => 'new-owner@example.com'])
        ->expectsOutputToContain('Created new-owner@example.com with the password')
        ->assertSuccessful();

    expect(User::query()->where('email', 'new-owner@example.com')->exists())->toBeTrue();
});

it('refuses to run twice unless asked to rebuild', function () {
    User::factory()->create(['email' => 'owner@example.com']);
    $this->artisan('demo:seed', ['--owner' => 'owner@example.com'])->assertSuccessful();

    $this->artisan('demo:seed', ['--owner' => 'owner@example.com'])->assertFailed();
    $this->artisan('demo:seed', ['--owner' => 'owner@example.com', '--fresh' => true])->assertSuccessful();

    expect(Organization::query()->where('slug', 'ticketat-demo')->count())->toBe(1)
        ->and(Event::withoutGlobalScopes()->count())->toBe(13);
});

it('stays valid for a month: every event starts after it, and check-in is open all along', function () {
    User::factory()->create(['email' => 'owner@example.com']);

    $this->artisan('demo:seed', ['--owner' => 'owner@example.com'])->assertSuccessful();

    $events = Event::withoutGlobalScopes()->get()->keyBy('title');
    $live = $events->pull('Live Check-in Demo');

    // Nothing ends, or drops off the public list, before the next monthly rebuild
    expect($events->every(fn (Event $event) => $event->starts_at->isAfter(now()->addDays(31))))->toBeTrue()
        // Its badges scan at the gate from now (opens 3 hours before the start) for a month
        ->and($live->starts_at->isBefore(now()->addHours(3)))->toBeTrue()
        ->and($live->ends_at->isAfter(now()->addDays(31)))->toBeTrue();
});
