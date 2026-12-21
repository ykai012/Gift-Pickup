<?php

declare(strict_types=1);

namespace App\Http\Controllers\Recipient;

use App\Http\Controllers\Controller;
use App\Exceptions\VoucherAttemptLocked;
use App\Models\RedemptionOrder;
use App\Models\Store;
use App\Services\RedemptionService;
use App\Services\OrderAccessTokenService;
use App\Services\ShippingRegionPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class RedemptionController extends Controller
{
    public function shippingRegions(): JsonResponse
    {
        if (! config('shipping.mainland_enabled', false) || config('shipping.regions', []) === []) {
            return response()->json(['message' => '邮寄服务暂未开放。'], 503)->header('Cache-Control', 'no-store');
        }
        $regions = [];
        $blockedRegions = config('shipping.blocked_regions', []);
        foreach (config('shipping.regions', []) as $province => $cities) {
            if (! is_string($province) || ! is_array($cities)) continue;
            $cityRows = [];
            foreach ($cities as $city => $districts) {
                if (is_string($city) && is_array($districts)) {
                    $cityIsBlocked = false;
                    foreach ($blockedRegions as $blockedRegion) {
                        if (mb_stripos($province, (string) $blockedRegion) !== false || mb_stripos($city, (string) $blockedRegion) !== false) {
                            $cityIsBlocked = true;
                            break;
                        }
                    }
                    $validDistricts = array_values(array_filter($districts, static function ($district) use ($blockedRegions): bool {
                        if (! is_string($district)) return false;
                        foreach ($blockedRegions as $blockedRegion) {
                            if (mb_stripos($district, (string) $blockedRegion) !== false) return false;
                        }
                        return true;
                    }));
                    if (! $cityIsBlocked && $validDistricts !== []) {
                        $cityRows[] = ['name' => $city, 'districts' => $validDistricts];
                    }
                }
            }
            if ($cityRows !== []) $regions[] = ['name' => $province, 'cities' => $cityRows];
        }
        return response()->json(['data' => ['provinces' => $regions]])
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function store(
        Request $request,
        RedemptionService $redemptions,
        ShippingRegionPolicy $shippingRegions,
    ): JsonResponse {
        $input = $request->validate([
            'public_code' => ['required', 'string', 'max:32'],
            'secret_code' => ['required', 'string', 'max:16'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:80', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'recipient_name' => ['required', 'string', 'max:80'],
            'recipient_phone' => ['required', 'regex:/^1\d{10}$/'],
            'delivery_method' => ['required', 'in:pickup,shipping'],
            'store_code' => ['required_if:delivery_method,pickup', 'nullable', 'string', 'max:32'],
            'shipping_address' => ['required_if:delivery_method,shipping', 'array'],
            'shipping_address.province' => ['required_if:delivery_method,shipping', 'string', 'max:40'],
            'shipping_address.city' => ['required_if:delivery_method,shipping', 'string', 'max:40'],
            'shipping_address.district' => ['required_if:delivery_method,shipping', 'string', 'max:40'],
            'shipping_address.detail' => ['required_if:delivery_method,shipping', 'string', 'max:300'],
        ]);

        try {
            $pickupStoreId = null;
            $address = null;
            if ($input['delivery_method'] === 'pickup') {
                $pickupStoreId = Store::query()
                    ->where('code', $input['store_code'])
                    ->where('status', 'active')
                    ->value('id');
                if (! $pickupStoreId) {
                    throw new RuntimeException('The selected store is unavailable.');
                }
            }
            if ($input['delivery_method'] === 'shipping') {
                $shippingRegions->assertSupported($input['shipping_address']);
                $address = json_encode($input['shipping_address'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }

            $result = $redemptions->create(
                $input['public_code'],
                $input['secret_code'],
                [
                    'recipient_name' => $input['recipient_name'],
                    'recipient_phone' => $input['recipient_phone'],
                    'delivery_method' => $input['delivery_method'],
                    'store_id' => $pickupStoreId ? (int) $pickupStoreId : null,
                    'shipping_address' => $address,
                ],
                null,
                $input['idempotency_key'],
            );

            return response()->json(['data' => $result], 201)
                ->header('Cache-Control', 'no-store')
                ->header('Pragma', 'no-cache');
        } catch (VoucherAttemptLocked $exception) {
            return response()->json(['message' => '尝试次数过多，请半小时后再试。'], 429)
                ->header('Retry-After', (string) $exception->retryAfterSeconds)
                ->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '凭证无效或当前无法完成兑换，请联系客服。'], 422);
        }
    }

    public function show(
        Request $request,
        string $orderNo,
        OrderAccessTokenService $orderTokens,
    ): JsonResponse {
        $token = (string) $request->bearerToken();
        $order = RedemptionOrder::query()->where('order_no', $orderNo)->first();

        if (! $order || ! $orderTokens->matches($order, $token)) {
            return response()->json(['message' => '订单不存在或无法验证。'], 404);
        }

        $order->loadMissing('items');
        $data = [
            'order_no' => $order->order_no,
            'delivery_method' => $order->delivery_method,
            'status' => $order->status,
            'items' => $order->items->isEmpty()
                ? [['product_name' => $order->product?->name ?? '礼品', 'quantity' => 1]]
                : $order->items->map(static fn ($item): array => [
                    'product_name' => $item->product_name_snapshot,
                    'quantity' => (int) $item->quantity,
                ])->values()->all(),
            'carrier_code' => $order->carrier_code,
            'tracking_number' => $order->tracking_number,
            'package_weight_grams' => $order->package_weight_grams,
            'surcharge_due_cents' => $order->surcharge_due_cents,
            'surcharge_paid_cents' => $order->surcharge_paid_cents,
            'created_at' => $order->created_at?->toIso8601String(),
            'access_token_expires_at' => $order->access_token_expires_at?->toIso8601String(),
        ];
        if ($order->delivery_method === 'pickup' && $order->status === 'ready_for_pickup') {
            $data['pickup_code_available'] = true;
        }
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }

    public function cancel(
        Request $request,
        string $orderNo,
        RedemptionService $redemptions,
    ): JsonResponse {
        $token = (string) $request->bearerToken();
        try {
            $redemptions->cancelBeforePreparation($orderNo, $token);
            return response()->json(['data' => ['status' => 'cancelled_or_refund_pending']]);
        } catch (RuntimeException) {
            return response()->json(['message' => '订单不存在、无法验证或当前不能取消，请联系客服。'], 422);
        }
    }

    public function pickupCode(Request $request, string $orderNo, RedemptionService $redemptions): JsonResponse
    {
        try {
            $code = $redemptions->issuePickupCode($orderNo, (string) $request->bearerToken());
            return response()->json(['data' => ['pickup_code' => $code]])
                ->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
        } catch (RuntimeException) {
            return response()->json(['message' => '订单无法验证或尚未备货完成。'], 422);
        }
    }
}
