<?php

use App\Enums\EventStatus;
use App\Enums\OrganizationRole;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use App\Models\Venue;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->staff = memberOf($this->organization, OrganizationRole::Staff);
    $this->event = Event::factory()->for(Venue::factory()->for($this->organization))->published()
        ->create(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(10), 'title' => 'Graduation 2026']);
    $this->url = "/api/v1/organizations/{$this->organization->slug}/events/{$this->event->id}/gate-pass";
});

/**
 * The claims of a gate pass, and whether its signature checks out with the public key.
 *
 * @return array<string, mixed>
 */
function passClaims(string $token): array
{
    [$header, $claims, $signature] = explode('.', $token);
    $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));

    expect(json_decode($decode($header), true))->toBe(['alg' => 'EdDSA', 'typ' => 'JWT'])
        ->and(sodium_crypto_sign_verify_detached($decode($signature), "{$header}.{$claims}", base64_decode(config('gate_passes.public_key'))))->toBeTrue();

    return json_decode($decode($claims), true);
}

it('gives a gate member a signed pass for this event, and where to send check-ins', function () {
    $this->freezeSecond();
    config(['gate_passes.check_in_url' => 'https://checkin.example.com']);

    $response = $this->actingAs($this->staff)->postJson($this->url)
        ->assertCreated()
        ->assertJsonPath('data.checkInUrl', 'https://checkin.example.com')
        ->assertJsonPath('data.event', ['id' => $this->event->id, 'title' => 'Graduation 2026'])
        ->assertJsonPath('data.expiresAt', now()->addHours(4)->toIso8601String());

    expect(passClaims($response->json('data.token')))->toBe([
        'iss' => 'ticketat-api',
        'aud' => 'ticketat-checkin',
        'sub' => "member:{$this->staff->id}",
        'name' => $this->staff->name,
        'org' => $this->organization->id,
        'event' => $this->event->id,
        'iat' => now()->getTimestamp(),
        'exp' => now()->addHours(4)->getTimestamp(),
    ]);
});

it('stops working when the event ends, if that comes first', function () {
    $this->event->update(['ends_at' => now()->addHour()]);

    $token = $this->actingAs($this->staff)->postJson($this->url)->assertCreated()->json('data.token');

    expect(passClaims($token)['exp'])->toBe($this->event->ends_at->getTimestamp());
});

it('is not given once check-in is over, or before the event is published', function (string $change) {
    $change === 'ended'
        ? $this->event->update(['starts_at' => now()->subHours(5), 'ends_at' => now()->subMinute()])
        : $this->event->update(['status' => EventStatus::Draft]);

    $this->actingAs($this->staff)->postJson($this->url)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Check-in is closed for this event.');
})->with(['ended', 'draft']);

it('is for members of the organization only', function () {
    $this->actingAs(User::factory()->create())->postJson($this->url)->assertNotFound();
});

it('publishes the public key for the check-in service', function () {
    $this->getJson('/api/v1/gate-passes/public-key')
        ->assertOk()
        ->assertJsonPath('data.algorithm', 'Ed25519')
        ->assertJsonPath('data.publicKey', config('gate_passes.public_key'));
});

it('generates keys for .env', function () {
    $this->artisan('gate-passes:keys')
        ->expectsOutputToContain('GATE_PASS_SECRET_KEY=')
        ->expectsOutputToContain('GATE_PASS_PUBLIC_KEY=')
        ->assertSuccessful();
});
