<?php

return [

    /*
    | Gateway used when the client does not choose one: fake | stripe
    | "fake" needs no account and is only available when fake.enabled is true.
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

        /*
        | Local development and tests: a pretend checkout page you "pay" with one request.
        | Never enable in production.
        */
        'fake' => [
            'enabled' => (bool) env('PAYMENT_FAKE_ENABLED', env('APP_ENV') !== 'production'),
        ],
    ],

];
