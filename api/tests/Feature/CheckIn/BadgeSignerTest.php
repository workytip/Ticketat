<?php

use App\Exceptions\Badge\InvalidBadgeException;
use App\Models\Registration;
use App\Services\BadgeSigner;

beforeEach(function () {
    $this->registration = Registration::factory()->create(['reference' => 'TK-7Q2M9XKA']);
    $this->signer = app(BadgeSigner::class);
});

it('signs and verifies a badge', function () {
    $payload = $this->signer->sign($this->registration);

    expect($payload)->toStartWith("TK1.TK-7Q2M9XKA.{$this->registration->event_id}.")
        ->and($this->signer->verify($payload))->toBe(['reference' => 'TK-7Q2M9XKA', 'event_id' => $this->registration->event_id]);
});

it('verifies with the public key only', function () {
    $payload = $this->signer->sign($this->registration);
    config(['badges.secret_key' => null]);

    expect($this->signer->verify($payload)['reference'])->toBe('TK-7Q2M9XKA');
});

it('rejects edited or forged badges', function (Closure $tamper) {
    $this->signer->verify($tamper($this->signer->sign($this->registration)));
})->with([
    'other reference' => [fn (string $p) => str_replace('TK-7Q2M9XKA', 'TK-AAAAAAAA', $p)],
    'other event' => [fn (string $p) => preg_replace('/\.(\d+)\./', '.999999.', $p, 1)],
    'cut signature' => [fn (string $p) => substr($p, 0, -10)],
    'not a badge' => [fn () => 'https://example.com'],
    'reference only' => [fn () => 'TK-7Q2M9XKA'],
    'signed with another key' => [function (string $p) {
        $other = BadgeSigner::generateKeys();
        $real = config('badges.public_key');
        config(['badges.secret_key' => $other['secret'], 'badges.public_key' => $other['public']]);
        $forged = app(BadgeSigner::class)->sign(Registration::withoutGlobalScopes()->first());
        config(['badges.public_key' => $real]);

        return $forged;
    }],
])->throws(InvalidBadgeException::class);

it('prints new keys for .env', function () {
    $this->artisan('badges:keys')->expectsOutputToContain('BADGE_SECRET_KEY=')->expectsOutputToContain('BADGE_PUBLIC_KEY=')->assertSuccessful();
});
