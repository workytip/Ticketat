<?php

return [

    /*
    | Ed25519 keys (base64) that sign and verify badge QR codes.
    | Generate with: php artisan badges:keys
    |
    | The secret key stays on the API. The public key can be given to scanner
    | devices and services, which then verify badges offline; it cannot sign new ones.
    */
    'secret_key' => env('BADGE_SECRET_KEY'),
    'public_key' => env('BADGE_PUBLIC_KEY'),

    /*
    | Check-in opens this many minutes before the event starts and closes when it ends.
    */
    'check_in_opens_minutes_before' => (int) env('CHECK_IN_OPENS_MINUTES_BEFORE', 180),

];
