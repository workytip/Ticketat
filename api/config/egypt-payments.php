<?php

/*
| Configuration of workytip/laravel-egypt-payments (the payment gateways), with Ticketat's
| existing .env names. Which gateway is the default, and the Stripe keys, stay in
| config/payments.php: Stripe is Ticketat's own adapter (App\Services\Payments\StripeGateway).
*/

return [

    'default' => env('PAYMENT_GATEWAY', 'fake'),

    'timeout' => 20,

    'gateways' => [

        'paymob' => [
            'secret_key' => env('PAYMOB_SECRET_KEY'),
            'public_key' => env('PAYMOB_PUBLIC_KEY'),
            'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
            'api_key' => env('PAYMOB_API_KEY'),
            'integration_ids' => env('PAYMOB_INTEGRATION_IDS', ''),
            'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),
        ],

        'kashier' => [
            'merchant_id' => env('KASHIER_MERCHANT_ID'),
            'secret_key' => env('KASHIER_SECRET_KEY'),
            'api_key' => env('KASHIER_API_KEY'),
            'mode' => env('KASHIER_MODE', 'test'),
        ],

        /*
        | The fake "payment page" is the API's FakeGatewayController, which the web app
        | opens at /fake-gateway/{reference}. Payments are kept in the cache.
        */
        'fake' => [
            'enabled' => (bool) env('PAYMENT_FAKE_ENABLED', env('APP_ENV') !== 'production'),
            'checkout_url' => rtrim((string) env('APP_URL', 'http://localhost:8000'), '/').'/api/v1/fake-gateway/{reference}',
        ],
    ],

];
