<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\PrinterDevice;
use App\Models\Store;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticatePrinterDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('printing.enabled', false)) {
            return response()->json(['message' => '受控打印尚未开放。'], 503);
        }
        if (! $request->isSecure()) {
            return response()->json(['message' => '打印设备必须使用 HTTPS。'], 403);
        }
        $deviceId = (string) $request->header('X-Printer-Device');
        $secret = (string) $request->bearerToken();
        if (! preg_match('/^[A-Za-z0-9._:-]{3,80}$/', $deviceId)
            || ! preg_match('/^[a-f0-9]{64}$/', $secret)) {
            return response()->json(['message' => '打印设备未授权。'], 401);
        }

        return DB::transaction(function () use ($request, $next, $deviceId, $secret): Response {
            $device = PrinterDevice::query()->where('device_id', $deviceId)->first();
            if (! $device) {
                return response()->json(['message' => '打印设备未授权。'], 401);
            }
            // Keep store/device validity locked until the single-use response is
            // created, so disable/secret rotation cannot race authorization.
            $store = Store::query()->whereKey($device->store_id)->lockForUpdate()->first();
            $device = PrinterDevice::query()->whereKey($device->id)->lockForUpdate()->first();
            if (! $device || $device->status !== 'active' || ! $store || $store->status !== 'active'
                || ! hash_equals($device->secret_digest, hash('sha256', $secret))) {
                return response()->json(['message' => '打印设备未授权。'], 401);
            }

            $device->forceFill(['last_used_at' => now()])->save();
            $request->attributes->set('printer_device', $device);

            return $next($request);
        });
    }
}
