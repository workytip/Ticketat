<?php

use App\Enums\OrganizationRole;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\Venue;
use App\Services\BadgeSigner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // OAuth signing keys (gitignored): generated on machines that do not have them yet, such as CI.
    if (! file_exists(storage_path('oauth-private.key'))) {
        Artisan::call('passport:keys');
    }

    $this->organization = Organization::factory()->create();
    $this->owner = memberOf($this->organization, OrganizationRole::Owner);
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()
        ->create(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(5)]);
    $this->registration = Registration::factory()->for(TicketType::factory()->for($this->event))->create(['name' => 'Ahmed Ali']);
    $this->devicesUrl = "/api/v1/organizations/{$this->organization->slug}/scanner-devices";
});

/**
 * Register a device as the organizer and return its credentials.
 *
 * @return array{clientId: string, clientSecret: string}
 */
function registerDevice(string $name = 'Gate 2 tablet'): array
{
    return test()->actingAs(test()->owner)->postJson(test()->devicesUrl, ['name' => $name])->assertCreated()->json('data');
}

function deviceToken(array $device, string $scope = 'badges:scan'): TestResponse
{
    return test()->postJson('/api/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $device['clientId'],
        'client_secret' => $device['clientSecret'],
        'scope' => $scope,
    ]);
}

function asDevice(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/v1/device/check-ins', ['qr' => app(BadgeSigner::class)->sign(test()->registration)]);
}

describe('organizer', function () {
    it('registers a device and shows its secret only once', function () {
        $device = registerDevice();

        expect($device['clientSecret'])->toHaveLength(40)
            ->and($device['scope'])->toBe('badges:scan')
            ->and($device['tokenUrl'])->toEndWith('/api/oauth/token');

        $this->actingAs($this->owner)->getJson($this->devicesUrl)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Gate 2 tablet')
            ->assertJsonMissingPath('data.0.clientSecret');
    });

    it('is for owners and managers only', function () {
        $this->actingAs(memberOf($this->organization, OrganizationRole::Staff))
            ->postJson($this->devicesUrl, ['name' => 'X'])
            ->assertForbidden();
    });

    it('cannot revoke another organization\'s device', function () {
        $device = registerDevice();
        $other = Organization::factory()->create();

        $this->actingAs(memberOf($other, OrganizationRole::Owner))
            ->deleteJson("/api/v1/organizations/{$other->slug}/scanner-devices/{$device['clientId']}")
            ->assertNotFound();
    });
});

describe('device flow', function () {
    it('gets a token with client credentials and checks people in', function () {
        $device = registerDevice();
        $token = deviceToken($device)->assertOk()->assertJsonPath('token_type', 'Bearer')->json('access_token');

        asDevice($token)
            ->assertCreated()
            ->assertJsonPath('data.name', 'Ahmed Ali')
            ->assertJsonPath('data.gate', 'Gate 2 tablet')
            ->assertJsonPath('totals.checkedIn', 1);

        $checkIn = CheckIn::sole();
        expect($checkIn->scanner_client_id)->toBe($device['clientId'])
            ->and($checkIn->checked_in_by)->toBeNull();

        app('auth')->forgetGuards();
        $this->actingAs($this->owner)
            ->getJson("/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/check-ins")
            ->assertJsonPath('data.recent.0.scannedBy', 'Gate 2 tablet');
    });

    it('lists the organization\'s upcoming events for the device', function () {
        Event::factory()->published()->create(); // another organization
        $token = deviceToken(registerDevice())->json('access_token');
        app('auth')->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/device')
            ->assertOk()
            ->assertJsonPath('data.organization.slug', $this->organization->slug)
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.checkInOpen', true);
    });

    it('refuses a wrong secret or another scope', function () {
        $device = registerDevice();

        deviceToken([...$device, 'clientSecret' => 'wrong'])->assertUnauthorized();
        deviceToken($device, 'admin')->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
    });

    it('cannot check people in to another organization\'s event', function () {
        $token = deviceToken(registerDevice())->json('access_token');
        $otherRegistration = Registration::factory()->create();
        app('auth')->forgetGuards();

        $this->withToken($token)
            ->postJson('/api/v1/device/check-ins', ['qr' => app(BadgeSigner::class)->sign($otherRegistration)])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This badge is for another event.');
    });

    it('stops working as soon as the device is revoked', function () {
        $device = registerDevice();
        $token = deviceToken($device)->json('access_token');

        $this->actingAs($this->owner)->deleteJson("{$this->devicesUrl}/{$device['clientId']}")->assertOk();

        asDevice($token)->assertUnauthorized();
        deviceToken($device)->assertUnauthorized();
    });

    it('keeps user tokens and device tokens apart', function () {
        $token = deviceToken(registerDevice())->json('access_token');
        $userToken = $this->owner->createToken('web')->plainTextToken;

        asDevice($userToken)->assertUnauthorized();

        app('auth')->forgetGuards();
        $this->withToken($token)->getJson("/api/v1/organizations/{$this->organization->slug}")->assertUnauthorized();
    });
});
