<?php

use App\Enums\OrganizationRole;
use App\Enums\PaymentStatus;
use App\Models\Event;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::fake(['*/ready' => Http::response(['status' => 'ready', 'lag' => 0])]);
    $this->admin = User::factory()->create();
    $this->admin->forceFill(['is_admin' => true])->save();
});

it('hides the admin area from everyone else with a 404', function () {
    // Even the owner of an organization is not a platform admin
    Sanctum::actingAs(memberOf(Organization::factory()->create(), OrganizationRole::Owner));

    $this->getJson('/api/v1/admin/overview')->assertNotFound();
    $this->getJson('/api/v1/admin/users')->assertNotFound();
});

it('needs a signed-in user', function () {
    $this->getJson('/api/v1/admin/overview')->assertUnauthorized();
});

it('sums money per gateway and currency, across every organization', function () {
    Payment::factory()->create(['status' => PaymentStatus::Succeeded, 'amount' => 50000]);
    Payment::factory()->create(['status' => PaymentStatus::Refunded, 'amount' => 20000, 'refunded_amount' => 20000]);
    Payment::factory()->create(['status' => PaymentStatus::Failed, 'amount' => 99999]);
    Payment::factory()->create(['status' => PaymentStatus::Succeeded, 'amount' => 1000, 'currency' => 'USD']);
    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/v1/admin/overview')->assertOk();

    // Payments of four organizations (one per factory call); a failed one is not money
    expect($response->json('money'))->toEqual([
        ['gateway' => 'fake', 'currency' => 'EGP', 'payments' => 2, 'collected' => 70000, 'refunded' => 20000, 'net' => 50000],
        ['gateway' => 'fake', 'currency' => 'USD', 'payments' => 1, 'collected' => 1000, 'refunded' => 0, 'net' => 1000],
    ])->and($response->json('totals.organizations'))->toBe(4)
        ->and($response->json('health.checkIn'))->toBe(['status' => 'ready', 'lag' => 0]);
});

it('still loads when the check-in service is down', function () {
    Http::fake(['*/ready' => fn () => throw new ConnectionException('down')]);
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/overview')->assertOk()->assertJsonPath('health.checkIn.status', 'unreachable');
});

it('reports integration events still waiting for the relay, with the oldest time', function () {
    // Creating an event writes its outbox row (EventObserver); nothing has relayed it yet
    $event = Event::factory()->create();
    $oldest = OutboxEvent::query()->whereNull('published_at')->orderBy('id')->first();
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/overview')->assertOk()
        ->assertJsonPath('health.unpublishedEvents', OutboxEvent::query()->whereNull('published_at')->count())
        ->assertJsonPath('health.oldestUnpublishedAt', $oldest->occurred_at->toIso8601String());
});

it('lists events of every organization, with search', function () {
    Event::factory()->create(['title' => 'Cairo Jazz Night']);
    Event::factory()->create(['title' => 'Tech Summit']);
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/events?search=jazz')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Cairo Jazz Night');
});

it('lists organizations with member counts, and users with theirs', function () {
    $organization = Organization::factory()->create(['name' => 'Cairo Events']);
    $owner = memberOf($organization, OrganizationRole::Owner);
    memberOf($organization, OrganizationRole::Staff);
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/organizations?search=cairo')->assertOk()->assertJsonPath('data.0.members', 2);
    $this->getJson('/api/v1/admin/users?search='.urlencode($owner->email))->assertOk()
        ->assertJsonPath('data.0.organizations', 1)->assertJsonPath('data.0.isAdmin', false);
});

it('tells only the signed-in user whether they are an admin', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.isAdmin', true);
});

it('cannot be made admin through any request: only the command sets the flag', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sneaky', 'email' => 'sneaky@example.com', 'password' => 'password123',
        'passwordConfirmation' => 'password123', 'deviceName' => 'web', 'is_admin' => true, 'isAdmin' => true,
    ])->assertCreated();

    expect(User::query()->where('email', 'sneaky@example.com')->value('is_admin'))->toBeFalse();

    $this->artisan('admin:grant', ['email' => 'sneaky@example.com'])->assertSuccessful();
    expect(User::query()->where('email', 'sneaky@example.com')->value('is_admin'))->toBeTrue();
    $this->artisan('admin:grant', ['email' => 'sneaky@example.com', '--revoke' => true])->assertSuccessful();
    expect(User::query()->where('email', 'sneaky@example.com')->value('is_admin'))->toBeFalse();
    $this->artisan('admin:grant', ['email' => 'nobody@example.com'])->assertFailed();
});
