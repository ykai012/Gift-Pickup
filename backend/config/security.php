<?php

declare(strict_types=1);

return [
    /*
     * Put a random 32-byte-or-longer secret in the environment. Keep old
     * versions available while vouchers issued with them remain redeemable.
     * Never commit real values to source control.
     */
    'voucher_hmac_current_version' => (int) env('VOUCHER_HMAC_CURRENT_VERSION', 1),
    'voucher_hmac_keys' => array_filter([
        1 => env('VOUCHER_HMAC_KEY_V1'),
        2 => env('VOUCHER_HMAC_KEY_V2'),
        3 => env('VOUCHER_HMAC_KEY_V3'),
    ], static fn ($value) => is_string($value) && $value !== ''),
    'order_access_hmac_key' => env('ORDER_ACCESS_HMAC_KEY'),
    'order_access_token_ttl_days' => (int) env('ORDER_ACCESS_TOKEN_TTL_DAYS', 90),
];
