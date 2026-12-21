<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RedemptionOrder;
use RuntimeException;

final class OrderAccessTokenService
{
    /** @return array{token: string, digest: string, expires_at: \Illuminate\Support\Carbon} */
    public function issue(): array
    {
        $token = bin2hex(random_bytes(32));
        $ttlDays = max(1, min(365, (int) config('security.order_access_token_ttl_days', 90)));
        return ['token' => $token, 'digest' => $this->digest($token), 'expires_at' => now()->addDays($ttlDays)];
    }

    public function matches(RedemptionOrder $order, string $token): bool
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $token)) {
            return false;
        }

        if (! $order->access_token_expires_at || $order->access_token_expires_at->isPast()) {
            return false;
        }
        return hash_equals($order->access_token_digest, $this->digest($token));
    }

    /** @param array<string, mixed> $input */
    public function fingerprint(array $input): string
    {
        $key = config('security.order_access_hmac_key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('Order access HMAC key is missing or too short.');
        }

        ksort($input);
        $payload = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return hash_hmac('sha256', 'redemption-request:' . $payload, $key);
    }

    private function digest(string $token): string
    {
        $key = config('security.order_access_hmac_key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('Order access HMAC key is missing or too short.');
        }

        return hash_hmac('sha256', 'order-access-token:' . $token, $key);
    }
}
