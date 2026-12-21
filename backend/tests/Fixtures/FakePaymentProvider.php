<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\PaymentProvider;
use App\Models\Payment;
use App\Models\Refund;

final class FakePaymentProvider implements PaymentProvider
{
    public int $prepayCalls = 0;
    public int $refundCalls = 0;
    public bool $timeout = false;
    public ?array $prepayResult = null;
    public array $callback = [];
    public array $refundResult = ['status' => 'PROCESSING', 'provider_refund_id' => 'refund-provider-00001'];
    public array $paymentResult = ['status' => 'NOTPAY', 'provider_transaction_id' => null];

    public function key(): string { return 'wechat_pay'; }

    public function createPrepay(Payment $payment, array $credentials): array
    {
        $this->prepayCalls++;
        if ($this->timeout) throw new \RuntimeException('secret-provider-payload');
        return $this->prepayResult ?? ['client_parameters' => ['code_url' => 'weixin://wxpay/test-parameters'],
            'expires_at' => now()->addMinutes(10)->toIso8601String()];
    }

    public function createRefund(Refund $refund, array $credentials): array
    {
        $this->refundCalls++;
        if ($this->timeout) throw new \RuntimeException('secret-provider-payload');
        return $this->refundResult;
    }

    public function verifyAndParseCallback(string $rawBody, array $headers, array $credentials): array { return $this->callback; }
    public function queryPayment(Payment $payment, array $credentials): array { return $this->paymentResult; }
    public function queryRefund(Refund $refund, array $credentials): array { return $this->refundResult; }
}
