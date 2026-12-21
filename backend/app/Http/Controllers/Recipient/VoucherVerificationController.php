<?php

declare(strict_types=1);

namespace App\Http\Controllers\Recipient;

use App\Http\Controllers\Controller;
use App\Exceptions\VoucherAttemptLocked;
use App\Services\VoucherVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class VoucherVerificationController extends Controller
{
    public function __invoke(Request $request, VoucherVerificationService $verification): JsonResponse
    {
        $input = $request->validate([
            'public_code' => ['required', 'string', 'max:32'],
            'secret_code' => ['required', 'string', 'max:16'],
        ]);

        try {
            return response()->json([
                'data' => $verification->verify($input['public_code'], $input['secret_code']),
            ]);
        } catch (VoucherAttemptLocked $exception) {
            return response()->json(['message' => '尝试次数过多，请半小时后再试。'], 429)
                ->header('Retry-After', (string) $exception->retryAfterSeconds)
                ->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '卡片凭证无法验证，请核对卡片或联系客服。'], 422);
        }
    }
}
