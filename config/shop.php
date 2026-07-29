<?php

declare(strict_types=1);

return [

    /*
    |---------------------------------------------------------------------------
    | Phone numbers
    |---------------------------------------------------------------------------
    |
    | Numbers are stored in E.164. A number typed in national form ("011...")
    | is expanded using this country code — 20 is Egypt.
    |
    */

    'phone' => [
        'default_country_code' => env('PHONE_DEFAULT_COUNTRY_CODE', '20'),
    ],

    /*
    |---------------------------------------------------------------------------
    | One-time passwords
    |---------------------------------------------------------------------------
    |
    | OTP codes back both phone verification and password resets. There is no
    | real SMS gateway in this project, so `expose_in_response` lets local and
    | testing environments read the code straight out of the API response. It
    | is force-disabled outside those environments (see AppServiceProvider) so
    | a bad .env in production cannot leak codes.
    |
    */

    'otp' => [
        'length' => 6,
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 10),
        'throttle_per_hour' => (int) env('OTP_THROTTLE_PER_HOUR', 5),
        'expose_in_response' => (bool) env('OTP_EXPOSE_IN_RESPONSE', false),
    ],

    /*
    |---------------------------------------------------------------------------
    | Products
    |---------------------------------------------------------------------------
    */

    'products' => [
        'image_disk' => 'public',
        'image_directory' => 'products',
        'image_max_kilobytes' => 2048,
        'per_page' => 15,
        'max_per_page' => 100,
    ],

    /*
    |---------------------------------------------------------------------------
    | Orders
    |---------------------------------------------------------------------------
    |
    | `idempotency_ttl_minutes` is how long a client may replay the same
    | Idempotency-Key header and get the original order back instead of a
    | duplicate.
    |
    */

    'orders' => [
        'per_page' => 15,
        'max_per_page' => 100,
        'max_line_items' => 50,
        'max_quantity_per_line' => 1000,
        'idempotency_ttl_minutes' => 1440,
    ],

];
