<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\PaymentCallbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PaymentCallbackController extends Controller
{
    public function __invoke(Request $request, PaymentCallbackService $callbacks): JsonResponse
    {
        $provider = (string) config('payments.provider', '');
        $rawBody = $request->getContent();
        if (strlen($rawBody) > 65536) {
            return response()->json(['message' => '回调请求过大。'], 413)->header('Cache-Control', 'no-store');
        }
        if ($provider === '' || ! $callbacks->verifySignature(
            $rawBody,
            (string) $request->header('X-Payment-Timestamp'),
            (string) $request->header('X-Payment-Signature'),
        )) {
            return response()->json(['message' => '回调签名无效。'], 401);
        }
        try {
            $payload = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($payload)) throw new RuntimeException('Invalid callback payload.');
            $processed = $callbacks->process($provider, $payload, $rawBody);
            return response()->json(['data' => ['accepted' => true, 'processed' => $processed]])
                ->header('Cache-Control', 'no-store');
        } catch (\JsonException|RuntimeException) {
            return response()->json(['message' => '回调内容无效或业务状态不匹配。'], 400);
        }
    }
}
