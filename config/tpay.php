<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Tpay (tpay.com) gateway
|--------------------------------------------------------------------------
|
| Credentials, from the Tpay merchant panel (https://panel.tpay.com, sandbox:
| https://panel.sandbox.tpay.com):
|
|   client_id, client_secret  Integration -> API -> Open API keys
|   merchant_id               the `id` field Tpay sends in notifications; which panel
|                               field it equals is unverified (Task 8 check S4)
|   security_code             Settings -> Notifications (the notification security code)
|
*/

return [
    // One env variable switches both registry flags. There is no separate `enabled` key: nothing reads one.
    'active' => env('TPAY_ENABLED', false),
    'show_on_frontend' => env('TPAY_ENABLED', false),
    'sandbox' => env('TPAY_SANDBOX', true),
    'api_url' => env('TPAY_API_URL'),                       // null resolves from `sandbox`
    'production_api_url' => 'https://api.tpay.com',
    'sandbox_api_url' => 'https://openapi.sandbox.tpay.com',
    'client_id' => env('TPAY_CLIENT_ID'),
    'client_secret' => env('TPAY_CLIENT_SECRET'),
    'merchant_id' => env('TPAY_MERCHANT_ID'),               // optional; checked against notification `id` when set
    'security_code' => env('TPAY_SECURITY_CODE'),

    // Decision D4: fixed to PLN, not the shop base currency. Tpay settles PLN; other
    // currencies need a card-only contract arranged with Tpay.
    'supported_currencies' => ['PLN'],

    'group_id' => env('TPAY_GROUP_ID'),                     // optional: pin one payment group
    'channel_id' => env('TPAY_CHANNEL_ID'),                 // optional: pin one channel; wins over group_id
    'notification_url' => env('TPAY_NOTIFICATION_URL'),     // null resolves to url(TpayServiceProvider::WEBHOOK_PATH)
    'accept_test_notifications' => env('TPAY_ACCEPT_TEST_NOTIFICATIONS', false),
    'jws' => [
        'ca_path' => env('TPAY_JWS_CA_PATH'),               // null resolves to the bundled PEM for the environment
        'certificate_cache_ttl' => 7200,
    ],
    'reconcile_hours' => 72,
    'timeout' => env('TPAY_TIMEOUT', 10),
];
