<?php

declare(strict_types=1);

namespace App\Http\Controllers\Recipient;

use App\Http\Controllers\Controller;
use App\Exceptions\VoucherAttemptLocked;
use App\Models\GiftVoucher;
use App\Services\GiftEntitlementService;
use App\Services\VoucherVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PickupStoreController extends Controller
{
    public function __invoke(Request $request, VoucherVerificationService $verification, GiftEntitlementService $entitlements): JsonResponse
    {
        $input = $request->validate([
            'public_code' => ['required', 'string', 'max:32'],
            'secret_code' => ['required', 'string', 'max:16'],
        ]);

        try {
            $preview = $verification->verify($input['public_code'], $input['secret_code']);
            if (! $preview['supports_pickup']) {
                return response()->json(['message' => '该礼品不支持门店自提。'], 422);
            }

            $voucher = GiftVoucher::query()->where('public_code', $preview['public_code'])->firstOrFail();
            $stores = $entitlements->storesWithStock($entitlements->items($voucher))
                ->map(static fn ($store): array => [
                    'code' => $store->code, 'name' => $store->name, 'province' => $store->province,
                    'city' => $store->city, 'district' => $store->district, 'address' => $store->address,
                    'phone' => $store->phone, 'opening_hours' => $store->opening_hours,
                ])->values();

            return response()->json(['data' => $stores]);
        } catch (VoucherAttemptLocked $exception) {
            return response()->json(['message' => '尝试次数过多，请半小时后再试。'], 429)
                ->header('Retry-After', (string) $exception->retryAfterSeconds)
                ->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '卡片凭证无法验证，请核对卡片或联系客服。'], 422);
        }
    }
}
