<?php

return [
    /*
    |--------------------------------------------------------------------------
    | HMAC Secret Key
    |--------------------------------------------------------------------------
    | Used to validate request signatures on payment endpoints.
    | Generate a strong random key and set it in the .env file.
    | NEVER commit the actual secret to version control.
    */
    'hmac_secret' => env('HMAC_SECRET', ''),

    'demo_m2m_client_id' => env('M2M_DEMO_CLIENT_ID', 'test-m2m-client'),

    /*
    |--------------------------------------------------------------------------
    | Demo User Password
    |--------------------------------------------------------------------------
    | Used only by DatabaseSeeder in local/testing environments so browser auth
    | can be exercised with deterministic demo credentials. Production seeding
    | must not rely on or reset user passwords from this value.
    */
    'demo_user_password' => env('SENTINELPAY_DEMO_PASSWORD', 'password'),
    'demo_sender_email' => 'alice@sentinelpay.io',
    'demo_recipient_email' => 'bob@sentinelpay.io',

    /*
    |--------------------------------------------------------------------------
    | M2M Clients Configuration (Static / Environment Defined)
    |--------------------------------------------------------------------------
    | Pre-configured machine-to-machine clients with their own signing secrets
    | and explicit lists of allowed sender account UUIDs.
    | ApiClient database records will take precedence if found.
    */
    'm2m_clients' => [
        'test-m2m-client' => [
            'name' => 'Internal Service Client',
            'secret' => env('M2M_CLIENT_SECRET', env('HMAC_SECRET', 'test-hmac-secret-key-for-phpunit')),
            'allowed_accounts' => ['*'],
            'is_active' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Supported Currencies (ISO 4217)
    |--------------------------------------------------------------------------
    | The list of currency codes accepted by the transfer endpoint.
    | All codes must be exactly 3 characters per the ISO 4217 standard.
    */
    'supported_currencies' => [
        'AED', // UAE Dirham
        'AUD', // Australian Dollar
        'BRL', // Brazilian Real
        'CAD', // Canadian Dollar
        'CHF', // Swiss Franc
        'CNY', // Chinese Yuan
        'CZK', // Czech Koruna
        'DKK', // Danish Krone
        'EUR', // Euro
        'GBP', // British Pound Sterling
        'HKD', // Hong Kong Dollar
        'HUF', // Hungarian Forint
        'IDR', // Indonesian Rupiah
        'ILS', // Israeli New Shekel
        'INR', // Indian Rupee
        'JPY', // Japanese Yen
        'KRW', // South Korean Won
        'MXN', // Mexican Peso
        'MYR', // Malaysian Ringgit
        'NOK', // Norwegian Krone
        'NZD', // New Zealand Dollar
        'PHP', // Philippine Peso
        'PLN', // Polish Zloty
        'RON', // Romanian Leu
        'SAR', // Saudi Riyal
        'SEK', // Swedish Krona
        'SGD', // Singapore Dollar
        'THB', // Thai Baht
        'TRY', // Turkish Lira
        'TWD', // New Taiwan Dollar
        'UAH', // Ukrainian Hryvnia
        'USD', // United States Dollar
        'ZAR', // South African Rand
    ],
];
