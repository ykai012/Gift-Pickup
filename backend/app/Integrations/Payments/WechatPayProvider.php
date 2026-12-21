<?php

declare(strict_types=1);

namespace App\Integrations\Payments;

use App\Contracts\PaymentProvider;
use App\Models\Payment;
use App\Models\Refund;
use RuntimeException;
use WeChatPay\Builder;
use WeChatPay\BuilderChainable;
use WeChatPay\Crypto\AesGcm;
use WeChatPay\Crypto\Rsa;

/** Native QR protocol implementation; intentionally not registered for live use. */
final class WechatPayProvider implements PaymentProvider
{
    public function __construct(private readonly ?\GuzzleHttp\HandlerStack $httpHandler = null)
    {
    }

    public function key(): string
    {
        return 'wechat_pay';
    }

    public function createPrepay(Payment $payment, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($payment, $credentials): array {
            $expires = now()->addMinutes(15)->toIso8601String();
            $data = $this->decode((string) $this->client($credentials)->chain('v3/pay/transactions/native')->post([
                'json' => [
                    'appid' => $credentials['app_id'], 'mchid' => $credentials['merchant_id'],
                    'out_trade_no' => $payment->payment_no, 'description' => '礼品邮寄运费补差价',
                    'time_expire' => $expires, 'notify_url' => $this->notifyUrl($credentials),
                    'amount' => ['total' => $payment->amount_cents, 'currency' => 'CNY'],
                ],
            ])->getBody());
            $url = $data['code_url'] ?? null;
            if (! is_string($url) || strlen($url) > 512 || ! str_starts_with($url, 'weixin://wxpay/')) {
                throw new RuntimeException('Invalid payment QR response.');
            }
            return ['client_parameters' => ['code_url' => $url], 'expires_at' => $expires];
        });
    }

    public function createRefund(Refund $refund, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($refund, $credentials): array {
            $payment = Payment::query()->findOrFail($refund->payment_id);
            $data = $this->decode((string) $this->client($credentials)->chain('v3/refund/domestic/refunds')->post([
                'json' => [
                    'out_trade_no' => $payment->payment_no, 'out_refund_no' => $refund->refund_no,
                    'notify_url' => $this->notifyUrl($credentials),
                    'amount' => ['refund' => $refund->amount_cents, 'total' => $payment->amount_cents, 'currency' => 'CNY'],
                ],
            ])->getBody());
            return $this->refundResult($data, $refund, $payment);
        });
    }

    public function queryPayment(Payment $payment, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($payment, $credentials): array {
            $data = $this->decode((string) $this->client($credentials)
                ->chain('v3/pay/transactions/out-trade-no/{out_trade_no}')->get([
                    'out_trade_no' => $payment->payment_no, 'query' => ['mchid' => $credentials['merchant_id']],
                ])->getBody());
            $this->assertMerchant($data, $credentials, true);
            if (($data['out_trade_no'] ?? null) !== $payment->payment_no
                || ($data['amount']['total'] ?? null) !== $payment->amount_cents
                || ($data['amount']['currency'] ?? null) !== 'CNY') throw new RuntimeException('Payment identity mismatch.');
            return ['status' => $data['trade_state'] ?? '', 'provider_transaction_id' => $data['transaction_id'] ?? null];
        });
    }

    public function queryRefund(Refund $refund, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($refund, $credentials): array {
            $data = $this->decode((string) $this->client($credentials)
                ->chain('v3/refund/domestic/refunds/{out_refund_no}')->get(['out_refund_no' => $refund->refund_no])->getBody());
            return $this->refundResult($data, $refund, Payment::query()->findOrFail($refund->payment_id));
        });
    }

    public function verifyAndParseCallback(#[\SensitiveParameter] string $rawBody, array $headers, #[\SensitiveParameter] array $credentials): array
    {
        return $this->safe(function () use ($rawBody, $headers, $credentials): array {
            $headers = array_change_key_case($headers, CASE_LOWER);
            $timestamp = $headers['wechatpay-timestamp'] ?? '';
            $nonce = $headers['wechatpay-nonce'] ?? '';
            $serial = $headers['wechatpay-serial'] ?? '';
            $signature = $headers['wechatpay-signature'] ?? '';
            if (strlen($rawBody) > 65536 || ! preg_match('/^\d{10}$/', $timestamp)
                || abs(time() - (int) $timestamp) > 300 || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $nonce)
                || ! isset($this->publicKeys($credentials)[$serial]) || strlen($signature) > 1024
                || ! Rsa::verify($timestamp."\n".$nonce."\n".$rawBody."\n", $signature, $this->publicKeys($credentials)[$serial])) {
                throw new RuntimeException('Invalid callback signature.');
            }
            $envelope = $this->decode($rawBody);
            $resource = $envelope['resource'] ?? [];
            if (($envelope['resource_type'] ?? '') !== 'encrypt-resource'
                || ($resource['algorithm'] ?? '') !== 'AEAD_AES_256_GCM'
                || ! is_string($resource['nonce'] ?? null) || strlen($resource['nonce']) !== 12
                || ! is_string($resource['ciphertext'] ?? null)
                || ! is_string($resource['associated_data'] ?? null)
                || strlen($credentials['api_v3_key'] ?? '') !== 32) throw new RuntimeException('Invalid callback resource.');
            $data = $this->decode(AesGcm::decrypt($resource['ciphertext'], $credentials['api_v3_key'], $resource['nonce'], $resource['associated_data']));
            $type = $envelope['event_type'] ?? '';
            $this->assertMerchant($data, $credentials, $type === 'TRANSACTION.SUCCESS');
            if ($type === 'TRANSACTION.SUCCESS' && ($data['trade_state'] ?? '') === 'SUCCESS') {
                if (($data['amount']['currency'] ?? '') !== 'CNY') throw new RuntimeException('Invalid currency.');
                return [
                    'event_id' => $envelope['id'] ?? null, 'event_type' => 'payment.succeeded',
                    'payment_no' => $data['out_trade_no'] ?? null,
                    'provider_transaction_id' => $data['transaction_id'] ?? null,
                    'amount_cents' => $data['amount']['total'] ?? null,
                ];
            }
            if ($type === 'REFUND.SUCCESS' && ($data['refund_status'] ?? '') === 'SUCCESS') {
                if (($data['amount']['currency'] ?? '') !== 'CNY') throw new RuntimeException('Invalid currency.');
                return [
                    'event_id' => $envelope['id'] ?? null, 'event_type' => 'refund.succeeded',
                    'refund_no' => $data['out_refund_no'] ?? null, 'payment_no' => $data['out_trade_no'] ?? null,
                    'provider_transaction_id' => $data['transaction_id'] ?? null,
                    'provider_refund_id' => $data['refund_id'] ?? null, 'amount_cents' => $data['amount']['refund'] ?? null,
                ];
            }
            throw new RuntimeException('Unsupported callback event.');
        });
    }

    private function client(#[\SensitiveParameter] array $credentials): BuilderChainable
    {
        foreach (['merchant_id', 'merchant_serial', 'merchant_private_key', 'app_id'] as $field) {
            if (empty($credentials[$field])) throw new RuntimeException('Incomplete merchant configuration.');
        }
        $options = [
            'mchid' => $credentials['merchant_id'], 'serial' => $credentials['merchant_serial'],
            'privateKey' => Rsa::from($credentials['merchant_private_key'], Rsa::KEY_TYPE_PRIVATE),
            'certs' => $this->publicKeys($credentials),
            'timeout' => 15, 'connect_timeout' => 5, 'allow_redirects' => false,
        ];
        if ($this->httpHandler !== null) $options['handler'] = $this->httpHandler;
        return Builder::factory($options);
    }

    private function publicKeys(#[\SensitiveParameter] array $credentials): array
    {
        $keys = [];
        if (! empty($credentials['platform_certificate'])) {
            $cert = openssl_x509_parse($credentials['platform_certificate']);
            if (! $cert || ($cert['validFrom_time_t'] ?? PHP_INT_MAX) > time()
                || ($cert['validTo_time_t'] ?? 0) <= time()) throw new RuntimeException('Platform certificate expired.');
            $keys[strtoupper($cert['serialNumberHex'])] = Rsa::from($credentials['platform_certificate'], Rsa::KEY_TYPE_PUBLIC);
        }
        if (! empty($credentials['platform_public_key']) && preg_match('/^PUB_KEY_ID_[0-9]{1,64}$/', $credentials['platform_public_key_id'] ?? '')) {
            $keys[$credentials['platform_public_key_id']] = Rsa::from($credentials['platform_public_key'], Rsa::KEY_TYPE_PUBLIC);
        }
        if ($keys === []) throw new RuntimeException('No pinned platform verification key.');
        return $keys;
    }

    private function assertMerchant(array $data, #[\SensitiveParameter] array $credentials, bool $checkApp): void
    {
        if (empty($credentials['merchant_id']) || ($data['mchid'] ?? null) !== $credentials['merchant_id']
            || ($checkApp && (empty($credentials['app_id']) || ($data['appid'] ?? null) !== $credentials['app_id']))) {
            throw new RuntimeException('Merchant identity mismatch.');
        }
    }

    private function refundResult(array $data, Refund $refund, Payment $payment): array
    {
        if (($data['out_refund_no'] ?? null) !== $refund->refund_no || ($data['out_trade_no'] ?? null) !== $payment->payment_no
            || ($data['transaction_id'] ?? null) !== $payment->provider_transaction_id
            || ($data['amount']['refund'] ?? null) !== $refund->amount_cents
            || ($data['amount']['total'] ?? null) !== $payment->amount_cents
            || ($data['amount']['currency'] ?? null) !== 'CNY') throw new RuntimeException('Refund identity mismatch.');
        return ['status' => $data['status'] ?? '', 'provider_refund_id' => $data['refund_id'] ?? null];
    }

    private function notifyUrl(array $credentials): string
    {
        $url = $credentials['notify_url'] ?? '';
        if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_QUERY) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null) throw new RuntimeException('Invalid callback URL.');
        return $url;
    }

    private function decode(#[\SensitiveParameter] string $body): array
    {
        if (strlen($body) > 65536) throw new RuntimeException('Provider response too large.');
        $value = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($value) || array_is_list($value)) throw new RuntimeException('Invalid provider response.');
        return $value;
    }

    private function safe(callable $operation): array
    {
        try {
            return $operation();
        } catch (\Throwable) {
            // SDK exceptions may hold signed requests, credentials and PII.
            throw new RuntimeException('WeChat Pay verification or request failed.');
        }
    }
}
