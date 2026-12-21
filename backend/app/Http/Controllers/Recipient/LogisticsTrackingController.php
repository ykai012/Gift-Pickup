<?php

declare(strict_types=1);

namespace App\Http\Controllers\Recipient;

use App\Http\Controllers\Controller;
use App\Models\RedemptionOrder;
use App\Services\LogisticsQueryService;
use App\Services\OrderAccessTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class LogisticsTrackingController extends Controller
{
    public function __invoke(Request $request, string $orderNo, OrderAccessTokenService $tokens, LogisticsQueryService $tracking): JsonResponse
    {
        $order = RedemptionOrder::query()->where('order_no', $orderNo)->first();
        if (! $order || ! $tokens->matches($order, (string) $request->bearerToken())) {
            return response()->json(['message' => '订单不存在或无法验证。'], 404)->header('Cache-Control', 'no-store, private');
        }
        try {
            return response()->json(['data' => $tracking->query($order)])->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $exception) {
            $unavailable = str_contains($exception->getMessage(), 'unavailable');
            return response()->json(['message' => $unavailable ? '物流查询暂不可用。' : '订单当前没有可查询的物流信息。'], $unavailable ? 503 : 409)
                ->header('Cache-Control', 'no-store, private');
        }
    }
}
