<?php

declare(strict_types=1);

return [
    // Both the complete carrier service area and excluded regions must be
    // supplied before shipping can be enabled. Format is documented in README.
    'mainland_enabled' => (bool) env('MAINLAND_SHIPPING_ENABLED', false),
    'blocked_regions' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SHIPPING_BLOCKED_REGIONS', '')),
    ))),
    'regions' => (static function (): array {
        $decoded = json_decode((string) env('SHIPPING_REGIONS_JSON', '[]'), true);
        return is_array($decoded) ? $decoded : [];
    })(),
];
