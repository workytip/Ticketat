<?php

use App\Exceptions\Badge\InvalidBadgeException;
use App\Services\BadgeSigner;

/**
 * The badge format is shared with the Go check-in service (contracts/badges-v1.json).
 * Both sides run these same cases, so neither can change the format alone.
 */
$contract = json_decode(file_get_contents(__DIR__.'/../../../../contracts/badges-v1.json'), true);

beforeEach(function () use ($contract) {
    config(['badges.public_key' => $contract['publicKey']]);
});

it('follows the shared badge contract', function (array $case) {
    if ($case['valid']) {
        expect(app(BadgeSigner::class)->verify($case['payload']))
            ->toBe(['reference' => $case['reference'], 'event_id' => $case['eventId']]);
    } else {
        expect(fn () => app(BadgeSigner::class)->verify($case['payload']))->toThrow(InvalidBadgeException::class);
    }
})->with(array_combine(array_column($contract['cases'], 'name'), array_map(fn (array $case) => [$case], $contract['cases'])));
