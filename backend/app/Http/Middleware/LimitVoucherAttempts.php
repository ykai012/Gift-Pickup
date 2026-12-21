<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class LimitVoucherAttempts
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $publicCode = strtoupper((string) $request->input('public_code', ''));
        $key = 'voucher-attempt:' . hash('sha256', $request->ip() . '|' . $publicCode);

        if ($this->limiter->tooManyAttempts($key, 8)) {
            return response()->json(['message' => '请求过于频繁，请稍后再试。'], 429);
        }

        $this->limiter->hit($key, 900);

        return $next($request);
    }
}
