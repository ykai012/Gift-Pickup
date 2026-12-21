<?php

use Illuminate\Support\Facades\Schedule;

// The host must run Laravel's scheduler every minute. This task is inert while
// NOTIFICATIONS_ENABLED=false or no reviewed adapter is available.
Schedule::command('notifications:outbox dispatch --limit=20')
    ->everyMinute()
    ->when(static fn (): bool => (bool) config('notifications.enabled', false))
    ->withoutOverlapping(2);

// Do not assume the current shared host has Cron; deployment validation must
// confirm that the scheduler invocation is actually available.
