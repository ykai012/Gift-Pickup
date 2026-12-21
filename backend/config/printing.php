<?php

declare(strict_types=1);

return [
    // Enable only for a reviewed local client and synthetic-data trials.
    'enabled' => (bool) env('LOCAL_PRINTING_ENABLED', false),
    'bridge_secret' => (string) env('LOCAL_PRINT_BRIDGE_SECRET', ''),
];
