<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentCallbackEvent;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PaymentCallbackService
{
    public function __construct(private readonly RedemptionService $redemptions)
    {
    }

    public function verifySignature(string $rawBody, string $timestamp, string $signature): bool
    {
        $secret = (string) config('payments.callback_hmac_secret', '');
        $maxAge = max(30, min(900, (int) config('payments.callback_max_age_seconds', 300)));
        // This generic HMAC is a local contract-test format, not a gateway
        // protocol. Do not let a production environment toggle enable it.
        if (! app()->environment('testing') || ! config('payments.enabled', false) || strlen($secret) < 32
            || ! preg_match('/^\d{10}$/', $timestamp)
            || abs(time() - (int) $timestamp) > $maxAge
            || ! preg_match('/^[a-f0-9]{64}$/', $signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp."\n".$rawBody, $secret), $signature);
    }

    /** @param array<string, mixed> $payload */
    public function process(string $provider, array $payload, string $rawBody): bool
    {
        $eventId = $payload['event_id'] ?? null;
        $eventType = $payload['event_type'] ?? null;
        if (! is_string($eventId) || ! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $eventId)
            || ! in_array($eventType, ['payment.succeeded', 'refund.succeeded'], true)) {
            throw new RuntimeException('Callback event is invalid.');
        }

        $payloadHash = hash('sha256', $rawBody);
        return DB::transaction(function () use ($provider, $eventId, $eventType, $payload, $payloadHash): bool {
            $existing = PaymentCallbackEvent::query()->where('provider', $provider)->where('event_id', $eventId)->lockForUpdate()->first();
            if ($existing) {
                if (! hash_equals($existing->payload_hash, $payloadHash)) {
                    throw new RuntimeException('Callback event ID was reused with a different payload.');
                }
                if ($existing->processing_status === 'processed') return false;
                throw new RuntimeException('Callback event is already being processed or failed.');
            }

            $event = PaymentCallbackEvent::query()->create([
                'provider' => $provider,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'payload_hash' => $payloadHash,
                'processing_status' => 'received',
            ]);

            if ($eventType === 'payment.succeeded') {
                $this->applyPaymentSuccess($provider, $payload);
            } else {
                $this->applyRefundSuccess($provider, $payload);
            }

            $event->forceFill(['processing_status' => 'processed', 'processed_at' => now()])->save();
            return true;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $payload */
    private function applyPaymentSuccess(string $provider, array $payload): void
    {
        $paymentNo = $payload['payment_no'] ?? null;
        $orderNo = $payload['order_no'] ?? null;
        $providerTransactionId = $payload['provider_transaction_id'] ?? null;
        $amount = $payload['amount_cents'] ?? null;
        if (! is_string($paymentNo) || ! is_string($orderNo) || ! is_string($providerTransactionId)
            || ! preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $providerTransactionId) || ! is_int($amount) || $amount < 1) {
            throw new RuntimeException('Payment callback fields are invalid.');
        }

        $payment = Payment::query()->where('payment_no', $paymentNo)->lockForUpdate()->firstOrFail();
        $order = \App\Models\RedemptionOrder::query()->whereKey($payment->redemption_order_id)->lockForUpdate()->firstOrFail();
        if ($payment->provider !== $provider || $order->order_no !== $orderNo || $payment->purpose !== 'shipping_surcharge'
            || (int) $payment->amount_cents !== $amount || (int) $order->surcharge_due_cents !== $amount) {
            throw new RuntimeException('Payment callback does not match the pending order.');
        }
        if ($payment->status === 'paid' && $payment->provider_transaction_id === $providerTransactionId) return;
        if ($payment->status !== 'pending' || $order->status !== 'awaiting_surcharge_payment') {
            throw new RuntimeException('Payment is not pending.');
        }

        $payment->forceFill([
            'status' => 'paid',
            'provider_transaction_id' => $providerTransactionId,
            'paid_at' => now(),
        ])->save();
        $this->redemptions->markSurchargePaid($orderNo, $amount);
    }

    /** @param array<string, mixed> $payload */
    private function applyRefundSuccess(string $provider, array $payload): void
    {
        $refundNo = $payload['refund_no'] ?? null;
        $providerRefundId = $payload['provider_refund_id'] ?? null;
        $amount = $payload['amount_cents'] ?? null;
        if (! is_string($refundNo) || ! is_string($providerRefundId)
            || ! preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $providerRefundId) || ! is_int($amount) || $amount < 1) {
            throw new RuntimeException('Refund callback fields are invalid.');
        }
        $refund = Refund::query()->where('refund_no', $refundNo)->lockForUpdate()->firstOrFail();
        $payment = Payment::query()->whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
        if ($payment->provider !== $provider || $payment->status !== 'paid') {
            throw new RuntimeException('Refund callback provider does not match the original payment.');
        }
        if ((int) $refund->amount_cents !== $amount || $refund->redemption_order_id !== $payment->redemption_order_id
            || $amount > (int) $payment->amount_cents) {
            throw new RuntimeException('Refund callback does not match the original payment.');
        }
        if ($refund->status === 'succeeded' && $refund->provider_refund_id === $providerRefundId) return;
        if ($refund->status !== 'pending') {
            throw new RuntimeException('Refund callback does not match a pending refund.');
        }
        $refund->forceFill(['status' => 'succeeded', 'provider_refund_id' => $providerRefundId, 'refunded_at' => now()])->save();
        $order = \App\Models\RedemptionOrder::query()->whereKey($refund->redemption_order_id)->lockForUpdate()->firstOrFail();
        if ($order->status === 'cancellation_pending_refund') {
            $this->redemptions->confirmCancellationRefund($order->order_no);
        }
    }
}
