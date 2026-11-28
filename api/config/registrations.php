<?php

return [

    /*
    | Minutes a paid registration keeps its spot while the attendee pays.
    */
    'payment_window_minutes' => (int) env('REGISTRATION_PAYMENT_WINDOW_MINUTES', 15),

    /*
    | Hours an approved paid registration keeps its spot. Longer than above,
    | because the attendee has to come back from the approval email.
    */
    'payment_window_after_approval_hours' => (int) env('REGISTRATION_PAYMENT_WINDOW_AFTER_APPROVAL_HOURS', 48),

    /*
    | Frontend page that shows a registration (link in emails):
    | {frontend_url}/registrations/{reference}?token={token}
    */
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

];
