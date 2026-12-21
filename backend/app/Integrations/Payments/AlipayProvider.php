<?php

declare(strict_types=1);

namespace App\Integrations\Payments;

use Alipay\EasySDK\Kernel\Config;
use Alipay\EasySDK\Kernel\AlipayConstants;
use Alipay\EasySDK\Kernel\EasySDKKernel;
use Alipay\EasySDK\Kernel\Util\Signer;
use App\Contracts\PaymentProvider;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** RSA2 public-key mode, using the official SDK for response verification. */
final class AlipayProvider implements PaymentProvider
{
    public function key(): string
    {
        return 'alipay';
    }

    public function createPrepay(Payment $payment, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($payment, $credentials): array {
            $data = $this->request('alipay.trade.precreate', [
                'out_trade_no' => $payment->payment_no, 'total_amount' => $this->yuan($payment->amount_cents),
                'subject' => '礼品邮寄运费补差价', 'timeout_express' => '15m',
            ], $credentials);
            $url = $data['qr_code'] ?? null;
            if (($data['out_trade_no'] ?? null) !== $payment->payment_no || ! is_string($url)
                || strlen($url) > 512 || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || parse_url($url, PHP_URL_HOST) !== 'qr.alipay.com'
                || parse_url($url, PHP_URL_USER) !== null) throw new RuntimeException('Invalid payment QR response.');
            return ['client_parameters' => ['code_url' => $url], 'expires_at' => now()->addMinutes(14)->toIso8601String()];
        });
    }

    public function createRefund(Refund $refund, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($refund, $credentials): array {
            $payment = Payment::query()->findOrFail($refund->payment_id);
            $data = $this->request('alipay.trade.refund', [
                'out_trade_no' => $payment->payment_no, 'out_request_no' => $refund->refund_no,
                'refund_amount' => $this->yuan($refund->amount_cents),
            ], $credentials);
            $this->assertTransaction($data, $payment);
            if ($this->cents($data['refund_fee'] ?? null) !== $refund->amount_cents) throw new RuntimeException('Refund amount mismatch.');
            // code=10000 is acceptance only. Query refund to resolve N/unknown.
            return ['status' => ($data['fund_change'] ?? '') === 'Y' ? 'SUCCESS' : 'PROCESSING',
                'provider_refund_id' => $refund->refund_no];
        });
    }

    public function queryPayment(Payment $payment, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($payment, $credentials): array {
            $data = $this->request('alipay.trade.query', ['out_trade_no' => $payment->payment_no], $credentials);
            if (($data['out_trade_no'] ?? null) !== $payment->payment_no
                || empty($credentials['seller_id']) || ($data['seller_id'] ?? null) !== $credentials['seller_id']
                || $this->cents($data['total_amount'] ?? null) !== $payment->amount_cents) throw new RuntimeException('Payment identity mismatch.');
            return ['status' => $data['trade_status'] ?? '', 'provider_transaction_id' => $data['trade_no'] ?? null];
        });
    }

    public function queryRefund(Refund $refund, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($refund, $credentials): array {
            $payment = Payment::query()->findOrFail($refund->payment_id);
            $data = $this->request('alipay.trade.fastpay.refund.query', [
                'out_trade_no' => $payment->payment_no, 'out_request_no' => $refund->refund_no,
            ], $credentials);
            $this->assertTransaction($data, $payment);
            if (($data['out_request_no'] ?? null) !== $refund->refund_no
                || $this->cents($data['refund_amount'] ?? null) !== $refund->amount_cents) throw new RuntimeException('Refund identity mismatch.');
            return ['status' => ($data['refund_status'] ?? '') === 'REFUND_SUCCESS' ? 'SUCCESS' : 'PROCESSING',
                'provider_refund_id' => $refund->refund_no];
        });
    }

    public function verifyAndParseCallback(#[\SensitiveParameter] string $rawBody, array $headers, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($rawBody, $credentials): array {
            if (strlen($rawBody) > 65536) throw new RuntimeException('Callback too large.');
            // Parse once and reject duplicate/nested keys instead of relying on
            // PHP's lossy form normalization before verifying a signature.
            $params = [];
            foreach (explode('&', $rawBody) as $pair) {
                $parts = explode('=', $pair, 2);
                $key = urldecode($parts[0]);
                $value = urldecode($parts[1] ?? '');
                if (! preg_match('/^[a-z][a-z0-9_]{0,79}$/', $key) || array_key_exists($key, $params)
                    || strlen($value) > 8192 || str_starts_with($value, '@')) throw new RuntimeException('Ambiguous form parameters.');
                $params[$key] = $value;
            }
            if (($params['sign_type'] ?? '') !== 'RSA2' || empty($params['sign'])
                || ! (new Signer())->verifyParams($params, $this->publicKeyBody($credentials))
                || empty($credentials['app_id']) || ($params['app_id'] ?? null) !== $credentials['app_id']
                || empty($credentials['seller_id']) || ($params['seller_id'] ?? null) !== $credentials['seller_id']
                || ! in_array($params['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
                throw new RuntimeException('Invalid callback signature or merchant.');
            }
            return [
                'event_id' => $params['notify_id'] ?? null, 'event_type' => 'payment.succeeded',
                'payment_no' => $params['out_trade_no'] ?? null, 'provider_transaction_id' => $params['trade_no'] ?? null,
                'amount_cents' => $this->cents($params['total_amount'] ?? null),
            ];
        });
    }

    private function request(string $method, array $business, #[\SensitiveParameter] array $credentials): array
    {
        $gateway = $credentials['gateway_url'] ?? '';
        if (! in_array($gateway, ['https://openapi.alipay.com/gateway.do', 'https://openapi-sandbox.dl.alipaydev.com/gateway.do'], true)) {
            throw new RuntimeException('Unsupported Alipay gateway.');
        }
        $notify = $credentials['notify_url'] ?? '';
        if (empty($credentials['app_id']) || parse_url($notify, PHP_URL_SCHEME) !== 'https'
            || parse_url($notify, PHP_URL_USER) !== null || parse_url($notify, PHP_URL_FRAGMENT) !== null) {
            throw new RuntimeException('Incomplete merchant configuration.');
        }
        $params = [
            'app_id' => $credentials['app_id'], 'method' => $method, 'format' => 'JSON', 'charset' => 'utf-8',
            'sign_type' => 'RSA2', 'timestamp' => now('Asia/Shanghai')->format('Y-m-d H:i:s'), 'version' => '1.0',
            'biz_content' => json_encode($business, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
        if ($method === 'alipay.trade.precreate') $params['notify_url'] = $notify;
        ksort($params);
        $content = implode('&', array_map(static fn ($key, $value): string => $key.'='.$value, array_keys($params), array_values($params)));
        $private = openssl_pkey_get_private($this->privateKeyPem($credentials['merchant_private_key'] ?? ''));
        if (! $private || ! openssl_sign($content, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Invalid private key.');
        $params['sign'] = base64_encode($signature);
        $response = Http::asForm()->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])->post($gateway, $params);
        if (! $response->successful() || strlen($response->body()) > 65536) throw new RuntimeException('Provider response failed.');
        $body = $response->body();
        $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $key = str_replace('.', '_', $method).'_response';
        $data = $decoded[$key] ?? null;
        if (! is_array($data) || ! is_string($decoded['sign'] ?? null)) throw new RuntimeException('Invalid response.');
        $kernel = new EasySDKKernel(new Config());
        if (! $kernel->verify([AlipayConstants::BODY_FIELD => $body, AlipayConstants::METHOD_FIELD => $method], $this->publicKeyBody($credentials))
            || ($data['code'] ?? '') !== '10000') throw new RuntimeException('Unverified provider response.');
        return $data;
    }

    private function publicKeyBody(#[\SensitiveParameter] array $credentials): string
    {
        $raw = $credentials['alipay_public_key'] ?? '';
        if (! str_contains($raw, '-----BEGIN PUBLIC KEY-----')) $raw = "-----BEGIN PUBLIC KEY-----\n".chunk_split($raw, 64, "\n")."-----END PUBLIC KEY-----";
        $key = openssl_pkey_get_public($raw);
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (! $details || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) throw new RuntimeException('Invalid platform key.');
        return preg_replace('/-----[^-]+-----|\s+/', '', $details['key']);
    }

    private function privateKeyPem(#[\SensitiveParameter] string $value): string
    {
        if (str_contains($value, '-----BEGIN')) return $value;
        $body = preg_replace('/\s+/', '', $value) ?? '';
        if ($body === '' || ! preg_match('/^[A-Za-z0-9+\/=]+$/', $body)) throw new RuntimeException('Invalid private key.');
        return "-----BEGIN RSA PRIVATE KEY-----\n".chunk_split($body, 64, "\n")."-----END RSA PRIVATE KEY-----";
    }

    private function yuan(int $cents): string
    {
        if ($cents < 1) throw new RuntimeException('Invalid amount.');
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function cents(mixed $yuan): int
    {
        if (! is_string($yuan) || ! preg_match('/^(0|[1-9]\d{0,6})(?:\.(\d{1,2}))?$/', $yuan, $match)) throw new RuntimeException('Invalid amount.');
        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    private function assertTransaction(array $data, Payment $payment): void
    {
        if (($data['out_trade_no'] ?? null) !== $payment->payment_no
            || ($data['trade_no'] ?? null) !== $payment->provider_transaction_id) throw new RuntimeException('Transaction identity mismatch.');
    }

    private function safe(callable $operation): array
    {
        try {
            return $operation();
        } catch (\Throwable) {
            throw new RuntimeException('Alipay verification or request failed.');
        }
    }
}
