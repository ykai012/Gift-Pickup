<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateLocalPrintBridge
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('printing.bridge_secret', '');
        $provided = (string) $request->header('X-Local-Print-Bridge');
        if (strlen($expected) < 64 || strlen($provided) !== strlen($expected) || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => '本机打印桥接未配对。'], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
