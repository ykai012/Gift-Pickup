<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Models\RedemptionOrder;
use App\Observers\RedemptionOrderObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind production implementations here as integrations are added.
    }

    public function boot(): void
    {
        // Keep sensitive values out of query and exception logs in production.
        RedemptionOrder::observe(RedemptionOrderObserver::class);
        RateLimiter::for('staff-exports', static fn (Request $request) =>
            Limit::perMinute(6)->by('staff-export:' . ($request->user()?->id ?? $request->ip())));
        RateLimiter::for('card-factory', static fn (Request $request) =>
            Limit::perMinute(3)->by('card-factory:' . ($request->user()?->id ?? $request->ip())));
    }
}
