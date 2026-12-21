<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class ShippingRegionPolicy
{
    /** @param array{province: string, city: string, district: string, detail: string} $address */
    public function assertSupported(array $address): void
    {
        if (! config('shipping.mainland_enabled', false)) {
            throw new RuntimeException('Shipping is temporarily unavailable.');
        }

        $blockedRegions = config('shipping.blocked_regions', []);
        $regions = config('shipping.regions', []);
        if (! is_array($blockedRegions) || ! is_array($regions) || $regions === []) {
            throw new RuntimeException('Shipping regions have not been configured.');
        }

        $province = trim($address['province'] ?? '');
        $city = trim($address['city'] ?? '');
        $district = trim($address['district'] ?? '');
        $provinceData = $regions[$province] ?? null;
        $cityData = is_array($provinceData) ? ($provinceData[$city] ?? null) : null;
        if (! is_array($cityData) || ! in_array($district, $cityData, true)) {
            throw new RuntimeException('The selected shipping region is unavailable.');
        }
        foreach ($blockedRegions as $blockedRegion) {
            foreach ([$province, $city, $district] as $value) {
                if (mb_stripos($value, (string) $blockedRegion) !== false) {
                    throw new RuntimeException('The selected shipping region is unavailable.');
                }
            }
        }
    }
}
