<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhook;

use App\Exceptions\PaymentUnavailable;
use App\Http\Controllers\Controller;
use App\Services\ProviderPaymentCallbackService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProviderPaymentCallbackController extends Controller
{
    public function __invoke(Request $request, string $provider, ProviderPaymentCallbackService $callbacks): Response
    {
        $body = $request->getContent();
        if (strlen($body) > 65536) return response('', 413)->header('Cache-Control', 'no-store');
        try {
            $headers = [];
            foreach (['Wechatpay-Signature', 'Wechatpay-Serial', 'Wechatpay-Timestamp', 'Wechatpay-Nonce'] as $key) {
                $headers[$key] = (string) $request->header($key);
            }
            $callbacks->process($provider, $body, $headers);
            return $provider === 'alipay'
                ? response('success', 200)->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store')
                : response('', 204)->header('Cache-Control', 'no-store');
        } catch (PaymentUnavailable) {
            return response('', 503)->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            return response('', 400)->header('Cache-Control', 'no-store');
        }
    }
}
