<?php

return [

    /*
    | The gateway used by EgyptPayments::gateway() without a name: paymob | kashier | fake
    */
    'default' => env('EGYPT_PAYMENTS_GATEWAY', 'fake'),

    /*
    | Seconds to wait for a gateway's API before giving up (GatewayException).
    */
    'timeout' => (int) env('EGYPT_PAYMENTS_TIMEOUT', 20),

    'gateways' => [

        /*
        | Paymob dashboard → Settings → API Keys (secret and public keys, test or live),
        | Settings → Account Info (HMAC secret, API key), Settings → Payment Integrations
        | (integration ids, comma separated: one per payment method to offer).
        | The API key is only needed for status().
        */
        'paymob' => [
            'secret_key' => env('PAYMOB_SECRET_KEY'),
            'public_key' => env('PAYMOB_PUBLIC_KEY'),
            'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
            'api_key' => env('PAYMOB_API_KEY'),
            'integration_ids' => env('PAYMOB_INTEGRATION_IDS', ''),
            'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),
        ],

        /*
        | Kashier dashboard: merchant id (MID-...), secret key, and Payment API key (it also
        | signs webhooks). mode: test | live, and use the keys of that mode.
        */
        'kashier' => [
            'merchant_id' => env('KASHIER_MERCHANT_ID'),
            'secret_key' => env('KASHIER_SECRET_KEY'),
            'api_key' => env('KASHIER_API_KEY'),
            'mode' => env('KASHIER_MODE', 'test'),
            'allowed_methods' => env('KASHIER_ALLOWED_METHODS', 'card,wallet'),
            'language' => env('KASHIER_LANGUAGE', 'en'),
        ],

        /*
        | Development and tests only. Never enable in production.
        | checkout_url: your fake "payment page"; "{reference}" is replaced by the reference
        | (otherwise it is added as ?reference=). Payments are kept in the cache store
        | cache_store (null = the default store).
        */
        'fake' => [
            // On only where it is safe by default: local development and tests. Staging,
            // production, or a missing APP_ENV need EGYPT_PAYMENTS_FAKE_ENABLED=true explicitly
            'enabled' => (bool) env('EGYPT_PAYMENTS_FAKE_ENABLED', in_array(env('APP_ENV'), ['local', 'testing'], true)),
            'secret' => env('EGYPT_PAYMENTS_FAKE_SECRET'),
            'checkout_url' => env('EGYPT_PAYMENTS_FAKE_CHECKOUT_URL', 'http://localhost/fake-checkout'),
            'cache_store' => env('EGYPT_PAYMENTS_FAKE_CACHE_STORE'),
        ],
    ],

];
