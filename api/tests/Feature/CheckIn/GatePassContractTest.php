<?php

use App\Services\GatePassIssuer;

/**
 * The gate pass format is shared with the Go check-in service (contracts/gate-passes-v1.json).
 * Here: the API signs the contract's claims to exactly the contract's tokens. The Go side
 * checks it accepts exactly the valid ones.
 */
$contract = json_decode(file_get_contents(__DIR__.'/../../../../contracts/gate-passes-v1.json'), true);
$issued = array_filter($contract['cases'], fn (array $case) => isset($case['claims']));

it('signs gate passes as the shared contract says', function (array $case) use ($contract) {
    config(['gate_passes.secret_key' => $contract['secretKey']]);

    expect(app(GatePassIssuer::class)->sign($case['claims']))->toBe($case['token']);
})->with(array_combine(array_column($issued, 'name'), array_map(fn (array $case) => [$case], $issued)));
