<?php

declare(strict_types=1);

namespace App\Http\Controllers\Recipient;

use App\Http\Controllers\Controller;
use App\Models\RedemptionOrder;
use App\Services\OrderAccessTokenService;
use App\Services\PaymentService;
use App\Exceptions\PaymentUnavailable;
use RuntimeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentController extends Controller
{
    public function prepay(Request $request, string $orderNo, OrderAccessTokenService $tokens, PaymentService $payments): JsonResponse
    {
        $order = RedemptionOrder::query()->where('order_no', $orderNo)->first();
        if (! $order || ! $tokens->matches($order, (string) $request->bearerToken())) {
            return response()->json(['message' => '订单不存在或无法验证。'], 404)->header('Cache-Control', 'no-store, private');
        }
        $input = $request->validate([
            'provider' => ['required', 'in:wechat_pay,alipay'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:80', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ]);
        try {
            $result = $payments->createSurchargePrepay($order, $input['provider'], $input['idempotency_key']);
            return response()->json(['data' => $result])->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $exception) {
            $status = $exception instanceof PaymentUnavailable ? 503 : 409;
            return response()->json(['message' => $status === 503 ? '在线支付尚未开放。' : '支付请求当前无法创建。'], $status)
                ->header('Cache-Control', 'no-store, private');
        }
    }
}
