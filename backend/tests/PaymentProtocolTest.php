<?php

declare(strict_types=1);

namespace Tests;

use App\Integrations\Payments\AlipayProvider;
use App\Integrations\Payments\WechatPayProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WeChatPay\Crypto\AesGcm;

final class PaymentProtocolTest extends TestCase
{
    private static \OpenSSLAsymmetricKey $key;
    private static string $public;

    public static function setUpBeforeClass(): void
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        if (PHP_OS_FAMILY === 'Windows') $options['config'] = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        self::$key = openssl_pkey_new($options);
        self::$public = openssl_pkey_get_details(self::$key)['key'];
    }

    private function wechatCredentials(): array
    {
        return ['merchant_id' => '1900000001', 'app_id' => 'wx-test-app', 'api_v3_key' => str_repeat('k', 32),
            'platform_public_key_id' => 'PUB_KEY_ID_10001', 'platform_public_key' => self::$public];
    }

    private function wechatCallback(array $data, string $type = 'TRANSACTION.SUCCESS', int $age = 0): array
    {
        $resource = ['algorithm' => 'AEAD_AES_256_GCM', 'nonce' => 'nonce1234567', 'associated_data' => 'transaction',
            'ciphertext' => AesGcm::encrypt(json_encode($data, JSON_THROW_ON_ERROR), str_repeat('k', 32), 'nonce1234567', 'transaction')];
        $raw = json_encode(['id' => 'wechat-event-0001', 'event_type' => $type, 'resource_type' => 'encrypt-resource', 'resource' => $resource], JSON_THROW_ON_ERROR);
        $timestamp = (string) (time() - $age);
        openssl_sign($timestamp."\ncallback_nonce\n".$raw."\n", $signature, self::$key, OPENSSL_ALGO_SHA256);
        return [$raw, ['Wechatpay-Timestamp' => $timestamp, 'Wechatpay-Nonce' => 'callback_nonce',
            'Wechatpay-Serial' => 'PUB_KEY_ID_10001', 'Wechatpay-Signature' => base64_encode($signature)]];
    }

    private function wechatPayment(): array
    {
        return ['mchid' => '1900000001', 'appid' => 'wx-test-app', 'trade_state' => 'SUCCESS',
            'out_trade_no' => 'PAY-TEST-123456', 'transaction_id' => 'wx-txn-001', 'amount' => ['total' => 1000, 'currency' => 'CNY']];
    }

    public function test_wechat_rsa_signature_and_aes_gcm_callback_are_verified_before_mapping(): void
    {
        [$raw, $headers] = $this->wechatCallback($this->wechatPayment());
        $result = (new WechatPayProvider())->verifyAndParseCallback($raw, $headers, $this->wechatCredentials());
        self::assertSame('payment.succeeded', $result['event_type']);
        self::assertSame(1000, $result['amount_cents']);
        self::assertSame('PAY-TEST-123456', $result['payment_no']);
        self::assertArrayNotHasKey('recipient', $result);
    }

    public function test_wechat_tampering_stale_timestamp_wrong_serial_and_wrong_merchant_are_rejected(): void
    {
        $adapter = new WechatPayProvider();
        [$raw, $headers] = $this->wechatCallback($this->wechatPayment());
        $cases = [[$raw.' ', $headers, $this->wechatCredentials()],
            [$raw, [...$headers, 'Wechatpay-Serial' => 'PUB_KEY_ID_99999'], $this->wechatCredentials()],
            [$raw, [...$headers, 'Wechatpay-Signature' => 'WECHATPAY/SIGNTEST/invalid'], $this->wechatCredentials()],
            [...$this->wechatCallback($this->wechatPayment(), age: 600), $this->wechatCredentials()],
            [...$this->wechatCallback([...$this->wechatPayment(), 'mchid' => 'different']), $this->wechatCredentials()],
            [...$this->wechatCallback([...$this->wechatPayment(), 'amount' => ['total' => 1000, 'currency' => 'USD']]), $this->wechatCredentials()],
            [$raw, $headers, [...$this->wechatCredentials(), 'api_v3_key' => str_repeat('x', 32)]]];
        foreach ($cases as [$body, $inputHeaders, $credentials]) {
            try {
                $adapter->verifyAndParseCallback($body, $inputHeaders, $credentials);
                self::fail('Unverified payment must be rejected.');
            } catch (RuntimeException $error) {
                self::assertSame('WeChat Pay verification or request failed.', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function test_wechat_refund_maps_original_transaction_and_refund_amount(): void
    {
        [$raw, $headers] = $this->wechatCallback([
            'mchid' => '1900000001', 'refund_status' => 'SUCCESS', 'out_trade_no' => 'PAY-TEST-123456',
            'out_refund_no' => 'REFUND-00001', 'transaction_id' => 'wx-txn-001', 'refund_id' => 'wx-refund-001',
            'amount' => ['refund' => 1000, 'total' => 1000, 'currency' => 'CNY'],
        ], 'REFUND.SUCCESS');
        $result = (new WechatPayProvider())->verifyAndParseCallback($raw, $headers, $this->wechatCredentials());
        self::assertSame('refund.succeeded', $result['event_type']);
        self::assertSame('wx-txn-001', $result['provider_transaction_id']);
        self::assertSame(1000, $result['amount_cents']);
    }

    public function test_wechat_sdk_signs_requests_and_rejects_tampered_http_responses(): void
    {
        $keyOptions = [];
        if (PHP_OS_FAMILY === 'Windows') $keyOptions['config'] = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        openssl_pkey_export(self::$key, $private, null, $keyOptions);
        $credentials = [...$this->wechatCredentials(), 'merchant_private_key' => $private,
            'merchant_serial' => 'MERCHANT_SERIAL_0001', 'notify_url' => 'https://merchant.example.com/api/webhooks/payments/wechat_pay'];
        $body = '{"code_url":"weixin://wxpay/http-test"}';
        $timestamp = (string) time();
        openssl_sign($timestamp."\nhttp_nonce\n".$body."\n", $signature, self::$key, OPENSSL_ALGO_SHA256);
        $headers = ['Wechatpay-Timestamp' => $timestamp, 'Wechatpay-Nonce' => 'http_nonce',
            'Wechatpay-Serial' => 'PUB_KEY_ID_10001', 'Wechatpay-Signature' => base64_encode($signature)];
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, $headers, $body),
            new \GuzzleHttp\Psr7\Response(200, $headers, str_replace('http-test', 'tampered', $body)),
        ]);
        $stack = \GuzzleHttp\HandlerStack::create($mock);
        $history = [];
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $adapter = new WechatPayProvider($stack);
        // Eloquent casts require Laravel only when setting attributes. A plain
        // payment test double supplies immutable scalar values to this adapter.
        $payment = new class extends \Illuminate\Database\Eloquent\Model {};
        $realPayment = new \App\Models\Payment();
        $realPayment->setRawAttributes(['payment_no' => 'PAY-WX-HTTP-000001', 'amount_cents' => 1000]);
        self::assertSame('weixin://wxpay/http-test', $adapter->createPrepay($realPayment, $credentials)['client_parameters']['code_url']);
        $request = $history[0]['request'];
        self::assertSame('api.mch.weixin.qq.com', $request->getUri()->getHost());
        self::assertSame('/v3/pay/transactions/native', $request->getUri()->getPath());
        preg_match_all('/(\w+)="([^"]+)"/', $request->getHeaderLine('Authorization'), $matches, PREG_SET_ORDER);
        $auth = [];
        foreach ($matches as $match) $auth[$match[1]] = $match[2];
        $content = "POST\n".$request->getRequestTarget()."\n".$auth['timestamp']."\n".$auth['nonce_str']."\n".(string) $request->getBody()."\n";
        self::assertSame(1, openssl_verify($content, base64_decode($auth['signature']), self::$public, OPENSSL_ALGO_SHA256));
        $this->expectException(RuntimeException::class);
        $adapter->createPrepay($realPayment, $credentials);
    }

    private function alipayCredentials(): array
    {
        return ['app_id' => '202600000000001', 'seller_id' => '2088000000000001', 'alipay_public_key' => self::$public];
    }

    private function alipayCallback(array $overrides = []): string
    {
        $params = array_replace([
            'notify_id' => 'alipay-notification-00001', 'app_id' => '202600000000001', 'seller_id' => '2088000000000001',
            'out_trade_no' => 'PAY-TEST-123456', 'trade_no' => 'ali-txn-001', 'trade_status' => 'TRADE_SUCCESS', 'total_amount' => '10.00',
        ], $overrides);
        ksort($params);
        $content = implode('&', array_map(static fn ($k, $v): string => $k.'='.$v, array_keys($params), array_values($params)));
        openssl_sign($content, $signature, self::$key, OPENSSL_ALGO_SHA256);
        return http_build_query([...$params, 'sign_type' => 'RSA2', 'sign' => base64_encode($signature)], '', '&', PHP_QUERY_RFC3986);
    }

    public function test_alipay_official_rsa2_verifier_maps_exact_decimal_amount(): void
    {
        $adapter = new AlipayProvider();
        $result = $adapter->verifyAndParseCallback($this->alipayCallback(), [], $this->alipayCredentials());
        self::assertSame(1000, $result['amount_cents']);
        self::assertSame('payment.succeeded', $result['event_type']);
        self::assertSame('ali-txn-001', $result['provider_transaction_id']);
        $result = $adapter->verifyAndParseCallback($this->alipayCallback(['total_amount' => '0.01']), [], $this->alipayCredentials());
        self::assertSame(1, $result['amount_cents']);
    }

    public function test_alipay_rejects_tampering_duplicate_keys_wrong_merchant_and_non_decimal_amount(): void
    {
        $raw = $this->alipayCallback();
        foreach ([str_replace('10.00', '11.00', $raw), $raw.'&total_amount=10.00',
            $this->alipayCallback(['app_id' => 'wrong-app']), $this->alipayCallback(['seller_id' => 'wrong-seller']),
            $this->alipayCallback(['trade_status' => 'WAIT_BUYER_PAY']), $this->alipayCallback(['total_amount' => '1e2']),
            $this->alipayCallback(['total_amount' => '10.001']), $raw.'&nested%5Bkey%5D=value'] as $body) {
            try {
                (new AlipayProvider())->verifyAndParseCallback($body, [], $this->alipayCredentials());
                self::fail('Invalid Alipay callback must be rejected.');
            } catch (RuntimeException $error) {
                self::assertSame('Alipay verification or request failed.', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }
}
