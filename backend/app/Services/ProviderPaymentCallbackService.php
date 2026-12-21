<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PaymentUnavailable;
use App\Models\Payment;
use App\Models\RedemptionOrder;
use App\Models\Refund;
use RuntimeException;

final class ProviderPaymentCallbackService
{
    public function __construct(
        private readonly IntegrationAdapterRegistry $adapters,
        private readonly IntegrationConfigService $configs,
        private readonly PaymentCallbackService $callbacks,
    ) {
    }

    public function process(string $provider, #[\SensitiveParameter] string $body, array $headers): bool
    {
        if (! config('payments.enabled', false) || ! in_array($provider, ['wechat_pay', 'alipay'], true)
            || ! $this->adapters->isAvailable($provider, $provider)) throw new PaymentUnavailable('Provider is unavailable.');
        $credentials = $this->configs->credentialsForAdapter($provider, $provider);
        $payload = $this->adapters->payment($provider)->verifyAndParseCallback($body, $headers, $credentials);
        // Native protocols return payment number, not our internal order number.
        $paymentNo = $payload['payment_no'] ?? null;
        if (! is_string($paymentNo)) throw new RuntimeException('Missing original payment.');
        $payment = Payment::query()->where('payment_no', $paymentNo)->first();
        if (! $payment || $payment->provider !== $provider) throw new RuntimeException('Payment provider mismatch.');
        $order = RedemptionOrder::query()->findOrFail($payment->redemption_order_id);
        if (($payload['event_type'] ?? '') === 'refund.succeeded') {
            $refund = Refund::query()->where('refund_no', $payload['refund_no'] ?? '')->first();
            if (! $refund || $refund->payment_id !== $payment->id
                || ($payload['provider_transaction_id'] ?? null) !== $payment->provider_transaction_id) {
                throw new RuntimeException('Refund transaction mismatch.');
            }
        }
        $payload['order_no'] = $order->order_no;
        return $this->callbacks->process($provider, $payload, $body);
    }
}
