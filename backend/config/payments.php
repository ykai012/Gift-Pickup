<?php

declare(strict_types=1);

return [
    // Real provider calls remain disabled until a provider adapter is reviewed.
    'enabled' => (bool) env('PAYMENTS_ENABLED', false),
    'provider' => env('PAYMENT_PROVIDER', ''),
    // For the generic signed-callback contract only. Provider-native signature
    // verification must replace this when the actual gateway is selected.
    'callback_hmac_secret' => env('PAYMENT_CALLBACK_HMAC_SECRET', ''),
    'callback_max_age_seconds' => (int) env('PAYMENT_CALLBACK_MAX_AGE_SECONDS', 300),
];
