<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\RedemptionOrder;
use App\Exceptions\PaymentUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PaymentService
{
    public function __construct(
        private readonly IntegrationAdapterRegistry $adapters,
        private readonly IntegrationConfigService $configs,
    )
    {
    }

    /** @return array<string, mixed> */
    public function createSurchargePrepay(
        RedemptionOrder $order,
        string $provider,
        string $idempotencyKey,
    ): array {
        if ($order->status !== 'awaiting_surcharge_payment' || (int) $order->surcharge_due_cents < 1) {
            throw new RuntimeException('Order has no pending shipping surcharge.');
        }
        if (! in_array($provider, ['wechat_pay', 'alipay'], true)
            || ! preg_match('/^[A-Za-z0-9._:-]{16,80}$/', $idempotencyKey)) {
            throw new RuntimeException('Payment request is invalid.');
        }

        if (! config('payments.enabled', false) || ! $this->adapters->isAvailable($provider, $provider)) {
            throw new PaymentUnavailable('The selected payment provider is unavailable.');
        }
        $credentials = $this->configs->credentialsForAdapter($provider, $provider);

        [$payment, $created] = DB::transaction(function () use ($order, $provider, $idempotencyKey): array {
            $lockedOrder = RedemptionOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrder->status !== 'awaiting_surcharge_payment'
                || (int) $lockedOrder->surcharge_due_cents < 1) {
                throw new RuntimeException('Order has no pending shipping surcharge.');
            }

            $existing = Payment::query()
                ->where('redemption_order_id', $lockedOrder->id)
                ->where('purpose', 'shipping_surcharge')
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                if ($existing->provider !== $provider || $existing->status !== 'pending'
                    || $existing->amount_cents !== (int) $lockedOrder->surcharge_due_cents) {
                    throw new RuntimeException('This payment request cannot be replayed.');
                }
                if (! is_array($existing->client_parameters) || ! $existing->prepay_expires_at
                    || $existing->prepay_expires_at->isPast()) {
                    throw new RuntimeException('This payment request is already pending or its prepay data expired.');
                }
                return [$existing, false];
            }

            // A different browser key or payment channel must not create a
            // second charge while a previous request may have reached a bank.
            if (Payment::query()->where('redemption_order_id', $lockedOrder->id)
                ->where('purpose', 'shipping_surcharge')->whereIn('status', ['pending', 'paid'])->exists()) {
                throw new RuntimeException('An existing payment requires reconciliation.');
            }

            $payment = Payment::query()->create([
                'payment_no' => 'PAY-' . now()->format('Ymd') . '-' . Str::upper(Str::random(16)),
                'redemption_order_id' => $lockedOrder->id,
                'purpose' => 'shipping_surcharge',
                'idempotency_key' => $idempotencyKey,
                'amount_cents' => (int) $lockedOrder->surcharge_due_cents,
                'status' => 'pending',
                'provider' => $provider,
            ]);

            return [$payment, true];
        }, attempts: 3);

        if (! $created) return $this->serializePrepay($payment);

        // Keep external HTTP out of a database transaction. Payment number is
        // the immutable provider idempotency key. If the response is lost, do
        // not blindly create another provider transaction; reconcile it first.
        try {
            $prepay = $this->adapters->payment($provider)->createPrepay($payment, $credentials);
        } catch (\Throwable) {
            // A timeout or failed signature does not prove that the bank did
            // not receive the request. Keep the durable pending record.
            throw new RuntimeException('Payment result is unknown; reconciliation is required.');
        }
        $parameters = $prepay['client_parameters'] ?? null;
        $expiresAt = $prepay['expires_at'] ?? null;
        if (! is_array($parameters) || $parameters === [] || count($parameters) > 12
            || ! is_string($expiresAt) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $expiresAt)) {
            throw new RuntimeException('Payment provider returned an invalid prepay response.');
        }
        $allowedParameters = ['code_url', 'appId', 'timeStamp', 'nonceStr', 'package', 'signType', 'paySign', 'order_string'];
        foreach ($parameters as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $key)
                || ! in_array($key, $allowedParameters, true)
                || ! is_string($value) || strlen($value) > 4096) {
                throw new RuntimeException('Payment provider returned invalid client parameters.');
            }
        }
        try {
            $expires = new \DateTimeImmutable($expiresAt);
        } catch (\Throwable) {
            throw new RuntimeException('Payment provider returned an invalid prepay expiry.');
        }
        if ($expires <= new \DateTimeImmutable('now') || $expires > new \DateTimeImmutable('+30 minutes')) {
            throw new RuntimeException('Payment provider prepay expiry is outside the allowed window.');
        }
        $payment = DB::transaction(function () use ($payment, $parameters, $expires): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending' || $locked->client_parameters !== null) {
                throw new RuntimeException('Payment prepay response can no longer be stored.');
            }
            $locked->forceFill(['client_parameters' => $parameters, 'prepay_expires_at' => $expires])->save();
            return $locked;
        });
        return $this->serializePrepay($payment);
    }

    /** @return array<string, mixed> */
    private function serializePrepay(Payment $payment): array
    {
        return [
            'payment_no' => $payment->payment_no,
            'provider' => $payment->provider,
            'amount_cents' => $payment->amount_cents,
            'prepay' => [
                'client_parameters' => $payment->client_parameters,
                'expires_at' => $payment->prepay_expires_at?->toIso8601String(),
            ],
        ];
    }
}
