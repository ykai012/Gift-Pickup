<?php

declare(strict_types=1);

return [
    // Outbox events may be recorded while all outbound delivery is disabled.
    'enabled' => (bool) env('NOTIFICATIONS_ENABLED', false),
    'driver' => env('NOTIFICATION_DRIVER', ''),
    'max_attempts' => (int) env('NOTIFICATION_MAX_ATTEMPTS', 5),
    'max_age_seconds' => (int) env('NOTIFICATION_MAX_AGE_SECONDS', 86400),
];
