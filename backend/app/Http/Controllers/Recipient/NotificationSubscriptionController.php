<?php

declare(strict_types=1);

namespace App\Http\Controllers\Recipient;

use App\Http\Controllers\Controller;
use App\Models\RedemptionOrder;
use App\Services\OrderAccessTokenService;
use App\Services\WechatSubscriptionIdentityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class NotificationSubscriptionController extends Controller
{
    public function show(Request $request, string $orderNo, OrderAccessTokenService $tokens): JsonResponse
    {
        $order = RedemptionOrder::query()->where('order_no', $orderNo)->first();
        if (! $order || ! $tokens->matches($order, (string) $request->bearerToken())) {
            return response()->json(['message' => '订单不存在或无法验证。'], 404)->header('Cache-Control', 'no-store, private');
        }
        $config = \App\Models\IntegrationConfig::query()->where('integration_key', 'wechat_subscription')->where('enabled', true)->first();
        $settings = $config?->settings ?? [];
        $templates = array_values(array_filter([
            $settings['template_ready'] ?? null,
            $settings['template_shipped'] ?? null,
            $settings['template_payment'] ?? null,
        ], static fn ($value): bool => is_string($value) && preg_match('/^[A-Za-z0-9_-]{6,80}$/', $value) === 1));
        if ($templates === []) return response()->json(['message' => '通知授权暂不可用。'], 503)->header('Cache-Control', 'no-store, private');
        return response()->json(['data' => ['template_ids' => array_values(array_unique($templates))]])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $orderNo, OrderAccessTokenService $tokens, WechatSubscriptionIdentityService $identity): JsonResponse
    {
        $order = RedemptionOrder::query()->where('order_no', $orderNo)->first();
        if (! $order || ! $tokens->matches($order, (string) $request->bearerToken())) {
            return response()->json(['message' => '订单不存在或无法验证。'], 404)->header('Cache-Control', 'no-store, private');
        }
        $input = $request->validate([
            'code' => ['nullable', 'string', 'min:8', 'max:256'],
            'consents' => ['sometimes', 'array', 'min:1', 'max:5'],
            'consents.*' => ['required_with:code', 'in:accept,reject'],
            'sms_consent' => ['sometimes', 'boolean'],
        ]);
        try {
            if (array_key_exists('sms_consent', $input)) $identity->registerSms($order, (bool) $input['sms_consent']);
            if (isset($input['code'], $input['consents'])) $identity->register($order, $input['code'], $input['consents']);
            if (! array_key_exists('sms_consent', $input) && ! isset($input['code'], $input['consents'])) {
                return response()->json(['message' => '请提交有效的通知授权。'], 422)->header('Cache-Control', 'no-store, private');
            }
            return response()->json(['data' => ['registered' => true]])->header('Cache-Control', 'no-store, private');
        } catch (\App\Exceptions\PaymentUnavailable) {
            return response()->json(['message' => '通知授权暂不可用。'], 503)->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException|\JsonException) {
            return response()->json(['message' => '通知授权无法保存。'], 422)->header('Cache-Control', 'no-store, private');
        }
    }
}
