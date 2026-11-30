<?php

return [

    /*
    | Gateway used when the client does not choose one: fake | paymob | kashier | stripe
    | Paymob, Kashier and the fake gateway come from workytip/laravel-egypt-payments
    | (their keys are in config/egypt-payments.php); Stripe is Ticketat's own adapter.
    */
    'default' => env('PAYMENT_GATEWAY', 'fake'),

    /*
    | How long a checkout page stays valid. Stripe requires at least 30 minutes.
    | Starting a checkout extends the registration's hold to this time.
    */
    'checkout_minutes' => (int) env('PAYMENT_CHECKOUT_MINUTES', 30),

    /*
    | Where the gateway sends the attendee back (frontend pages).
    */
    'success_url' => env('PAYMENT_SUCCESS_URL', env('FRONTEND_URL', 'http://localhost:5173').'/payments/success'),
    'cancel_url' => env('PAYMENT_CANCEL_URL', env('FRONTEND_URL', 'http://localhost:5173').'/payments/cancelled'),

    'gateways' => [
        'stripe' => [
            'secret' => env('STRIPE_SECRET'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        ],

    ],

];
