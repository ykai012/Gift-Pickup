<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\IntegrationConfig;
use App\Models\RedemptionOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class LogisticsQueryService
{
    public function __construct(
        private readonly IntegrationAdapterRegistry $adapters,
        private readonly IntegrationConfigService $configs,
    ) {
    }

    /** @return array{status: string, tracks: list<array<string, string>>, checked_at: string} */
    public function query(RedemptionOrder $order): array
    {
        if ($order->delivery_method !== 'shipping' || ! in_array($order->status, ['shipped', 'completed'], true)
            || ! $order->carrier_code || ! $order->tracking_number) throw new RuntimeException('Tracking is not available for this order.');
        $record = IntegrationConfig::query()->where('integration_key', 'logistics')->first();
        $provider = $record?->settings['provider'] ?? '';
        if (! is_string($provider) || ! $record?->enabled || ! $this->adapters->isAvailable('logistics', $provider)) {
            throw new RuntimeException('Logistics query is unavailable.');
        }
        $cacheKey = 'logistics-track:'.$provider.':'.hash('sha256', $order->order_no.'|'.$order->carrier_code.'|'.$order->tracking_number);
        $encrypted = Cache::get($cacheKey);
        if (is_string($encrypted)) {
            try { return json_decode(Crypt::decryptString($encrypted), true, 32, JSON_THROW_ON_ERROR); }
            catch (\Throwable) { Cache::forget($cacheKey); }
        }
        $phone = preg_replace('/\D/', '', (string) $order->recipient_phone);
        $lastFour = strlen($phone) >= 4 ? substr($phone, -4) : null;
        $result = $this->adapters->logistics($provider)->query(
            $order->carrier_code, $order->tracking_number, $lastFour,
            $this->configs->credentialsForAdapter('logistics', $provider),
        );
        $name = (string) ($order->recipient_name ?? '');
        $address = (string) ($order->shipping_address ?? '');
        $addressParts = json_decode($address, true);
        $sensitiveValues = array_filter([$name, (string) $order->recipient_phone, $lastFour, $address]);
        if (is_array($addressParts)) $sensitiveValues = [...$sensitiveValues, ...array_filter(array_values($addressParts), 'is_string')];
        foreach ($result['tracks'] as &$track) {
            $context = $track['context'] ?? '';
            foreach ($sensitiveValues as $sensitive) {
                if (mb_strlen($sensitive) >= 2) $context = preg_replace('/'.preg_quote($sensitive, '/').'/u', '[隐去]', $context) ?? $context;
            }
            $context = preg_replace('/(?<!\d)1\d{10}(?!\d)/', '[隐去手机号]', $context) ?? $context;
            $track['context'] = mb_substr($context, 0, 500);
            foreach (['status', 'time'] as $field) {
                $value = (string) ($track[$field] ?? '');
                foreach ($sensitiveValues as $sensitive) {
                    if (mb_strlen($sensitive) >= 2) $value = preg_replace('/'.preg_quote($sensitive, '/').'/u', '[隐去]', $value) ?? $value;
                }
                $track[$field] = preg_replace('/(?<!\d)1\d{10}(?!\d)/', '[隐去手机号]', mb_substr($value, 0, 60)) ?? mb_substr($value, 0, 60);
            }
        }
        unset($track);
        $result['tracks'] = array_values($result['tracks']);
        $result['tracks'] = array_slice($result['tracks'], 0, 100);
        Cache::put($cacheKey, Crypt::encryptString(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), now()->addMinutes(30));
        return $result;
    }
}
