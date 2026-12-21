<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PaymentUnavailable;
use App\Models\Payment;
use App\Models\RedemptionOrder;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PaymentReconciliationService
{
    public function __construct(
        private readonly IntegrationAdapterRegistry $adapters,
        private readonly IntegrationConfigService $configs,
        private readonly PaymentCallbackService $callbacks,
        private readonly AuditService $audit,
    ) {
    }

    public function reconcilePayment(string $paymentNo): string
    {
        $payment = Payment::query()->where('payment_no', $paymentNo)->firstOrFail();
        if ($payment->status === 'paid') return 'paid';
        if ($payment->status !== 'pending') throw new RuntimeException('Payment cannot be reconciled.');
        [$adapter, $credentials] = $this->configured($payment->provider);
        try {
            $result = $adapter->queryPayment($payment, $credentials);
        } catch (\Throwable) {
            throw new RuntimeException('Payment query failed; the payment remains pending.');
        }
        $status = $result['status'] ?? '';
        if (in_array($status, ['SUCCESS', 'TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            $order = RedemptionOrder::query()->findOrFail($payment->redemption_order_id);
            $payload = [
                'event_id' => 'query-payment-'.$payment->payment_no,
                'event_type' => 'payment.succeeded', 'payment_no' => $payment->payment_no,
                'order_no' => $order->order_no, 'amount_cents' => $payment->amount_cents,
                'provider_transaction_id' => $result['provider_transaction_id'] ?? null,
            ];
            $this->callbacks->process($payment->provider, $payload, json_encode($payload, JSON_THROW_ON_ERROR));
            return 'paid';
        }
        // Only a verified, definitive close result permits a new payment.
        // NOTPAY/unknown/expired client parameters are not proof of closure.
        if (in_array($status, ['CLOSED', 'TRADE_CLOSED', 'REVOKED'], true)) {
            return DB::transaction(function () use ($payment): string {
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'pending') {
                    $locked->forceFill(['status' => 'closed', 'client_parameters' => null, 'prepay_expires_at' => null])->save();
                    $this->audit->record(eventType: 'payment.reconciled.closed', subjectType: 'payment', subjectId: (int) $locked->id,
                        after: ['status' => 'closed', 'source' => 'console']);
                }
                return $locked->status;
            });
        }
        return 'pending';
    }

    public function submitRefund(string $refundNo): string
    {
        $refund = Refund::query()->where('refund_no', $refundNo)->firstOrFail();
        $payment = Payment::query()->findOrFail($refund->payment_id);
        [$adapter, $credentials] = $this->configured($payment->provider);
        DB::transaction(function () use ($refund, $payment): void {
            $order = RedemptionOrder::query()->whereKey($refund->redemption_order_id)->lockForUpdate()->firstOrFail();
            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $locked = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending' || $locked->submitted_at !== null
                || $lockedPayment->status !== 'paid' || $lockedPayment->redemption_order_id !== $order->id
                || $order->status !== 'cancellation_pending_refund'
                || $locked->amount_cents !== $lockedPayment->amount_cents
                || $locked->amount_cents !== $order->surcharge_paid_cents) {
                throw new RuntimeException('Refund is already submitted or does not match a cancellation.');
            }
            // Commit the claim before HTTP. A crash or timeout must lead to
            // query/reconciliation, never an automatic second submission.
            $locked->forceFill(['submitted_at' => now()])->save();
            $this->audit->record(eventType: 'refund.submission.started', subjectType: 'refund', subjectId: (int) $locked->id,
                after: ['status' => 'pending', 'source' => 'console']);
        });
        try {
            $result = $adapter->createRefund($refund->fresh(), $credentials);
        } catch (\Throwable) {
            throw new RuntimeException('Refund result is unknown; query the original refund before taking further action.');
        }
        return $this->applyRefundResult($refund, $payment, $result);
    }

    public function reconcileRefund(string $refundNo): string
    {
        $refund = Refund::query()->where('refund_no', $refundNo)->firstOrFail();
        if ($refund->status === 'succeeded') return 'succeeded';
        if ($refund->status !== 'pending' || $refund->submitted_at === null) throw new RuntimeException('Refund was not submitted.');
        $payment = Payment::query()->findOrFail($refund->payment_id);
        [$adapter, $credentials] = $this->configured($payment->provider);
        try {
            $result = $adapter->queryRefund($refund, $credentials);
        } catch (\Throwable) {
            throw new RuntimeException('Refund query failed; the refund remains pending.');
        }
        return $this->applyRefundResult($refund, $payment, $result);
    }

    private function applyRefundResult(Refund $refund, Payment $payment, array $result): string
    {
        if (($result['status'] ?? '') !== 'SUCCESS') return 'pending';
        $payload = [
            'event_id' => 'query-refund-'.$refund->refund_no,
            'event_type' => 'refund.succeeded', 'refund_no' => $refund->refund_no,
            'amount_cents' => $refund->amount_cents, 'provider_refund_id' => $result['provider_refund_id'] ?? null,
        ];
        $this->callbacks->process($payment->provider, $payload, json_encode($payload, JSON_THROW_ON_ERROR));
        return 'succeeded';
    }

    private function configured(string $provider): array
    {
        if (! config('payments.enabled', false) || ! in_array($provider, ['wechat_pay', 'alipay'], true)) {
            throw new PaymentUnavailable('Payments are unavailable.');
        }
        return [$this->adapters->payment($provider), $this->configs->credentialsForAdapter($provider, $provider)];
    }
}
