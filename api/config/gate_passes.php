<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Gate passes (ADR 0007)
    |--------------------------------------------------------------------------
    |
    | A gate pass lets one member or scanner device check people in to one event at the
    | Go check-in service, which verifies it offline with the public key. It is an EdDSA
    | JWT signed with its own Ed25519 key pair (not the badge keys).
    | Generate with: php artisan gate-passes:keys
    |
    */

    'secret_key' => env('GATE_PASS_SECRET_KEY'),
    'public_key' => env('GATE_PASS_PUBLIC_KEY'),

    // A pass stops working after this long, or when check-in closes, whichever is first.
    // Short on purpose: it cannot be revoked, so a member removed from the organization
    // keeps a pass they already have until then. Scanners renew it while the API is up.
    'ttl_minutes' => (int) env('GATE_PASS_TTL_MINUTES', 240),

    // Where scanners send check-ins (the Go service), as reachable from their browser
    'check_in_url' => rtrim((string) env('CHECK_IN_URL', 'http://localhost:8090'), '/'),

];
