<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GiftVoucher;
use App\Models\InventoryBalance;
use App\Models\InventoryLedger;
use App\Models\RedemptionOrder;
use App\Models\Store;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class RedemptionService
{
    public function __construct(
        private readonly VoucherCodeService $codes,
        private readonly AuditService $audit,
        private readonly OrderAccessTokenService $orderTokens,
        private readonly ShippingRegionPolicy $shippingRegions,
        private readonly VoucherAttemptGuard $voucherAttempts,
        private readonly GiftEntitlementService $giftEntitlements,
    )
    {
    }

    /**
     * @param array{recipient_name: string, recipient_phone: string, delivery_method: 'pickup'|'shipping', store_id: int|null, shipping_address: string|null} $input
     * @return array{order_no: string, status: string, access_token: string}
     */
    public function create(
        string $publicCode,
        string $secretCode,
        array $input,
        ?int $shippingFulfillmentStoreId = null,
        ?string $idempotencyKey = null,
    ): array
    {
        $publicCode = strtoupper(trim($publicCode));
        $secretCode = VoucherCodeService::normalize($secretCode);
        $method = $input['delivery_method'] ?? '';

        if (! preg_match('/^(?:\d{16}|\d{12}|[A-HJ-NP-Z2-9]{12})$/', $publicCode)) {
            throw new RuntimeException('Voucher could not be verified.');
        }
        if (! preg_match('/^(?:\d{8}|[A-HJ-NP-Z2-9]{6}|\d{6}|[A-HJ-NP-Z2-9]{16})$/', $secretCode)) {
            throw new RuntimeException('Voucher could not be verified.');
        }
        if (! in_array($method, ['pickup', 'shipping'], true)) {
            throw new RuntimeException('Unsupported delivery method.');
        }
        if ($idempotencyKey === null || ! preg_match('/^[A-Za-z0-9._:-]{16,80}$/', $idempotencyKey)) {
            throw new RuntimeException('A valid idempotency key is required.');
        }

        $name = trim((string) ($input['recipient_name'] ?? ''));
        $phone = trim((string) ($input['recipient_phone'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80 || ! preg_match('/^1\d{10}$/', $phone)) {
            throw new RuntimeException('Recipient information is invalid.');
        }

        $requestFingerprint = $this->orderTokens->fingerprint([
            'public_code' => $publicCode,
            'secret_code' => $secretCode,
            'recipient_name' => $name,
            'recipient_phone' => $phone,
            'delivery_method' => $method,
            'store_id' => $input['store_id'] ?? null,
            'shipping_address' => $input['shipping_address'] ?? null,
        ]);

        $result = DB::transaction(function () use ($publicCode, $secretCode, $input, $method, $name, $phone, $shippingFulfillmentStoreId, $idempotencyKey, $requestFingerprint): array {
            $voucher = GiftVoucher::query()
                ->where('public_code', $publicCode)
                ->lockForUpdate()
                ->first();

            if (! $voucher) {
                return ['_voucher_verification_failed' => true];
            }
            $this->voucherAttempts->assertAllowed($voucher);
            if (! $voucher->matchesSecret($this->codes, $secretCode)) {
                return ['_voucher_verification_failed' => true, '_voucher_id' => (int) $voucher->id];
            }
            $this->voucherAttempts->clear($voucher);

            $existingOrder = RedemptionOrder::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existingOrder) {
                if ((int) $existingOrder->voucher_id !== (int) $voucher->id
                    || ! hash_equals($existingOrder->request_fingerprint, $requestFingerprint)) {
                    throw new RuntimeException('Voucher could not be verified.');
                }

                $newAccessToken = $this->orderTokens->issue();
                $existingOrder->forceFill([
                    'access_token_digest' => $newAccessToken['digest'],
                    'access_token_expires_at' => $newAccessToken['expires_at'],
                ])->save();

                return [
                    'order_no' => $existingOrder->order_no,
                    'status' => $existingOrder->status,
                    'access_token' => $newAccessToken['token'],
                    'access_token_expires_at' => $newAccessToken['expires_at']->toIso8601String(),
                ];
            }

            if ($voucher->status !== 'active' || ($voucher->expires_at && $voucher->expires_at->isPast())) {
                throw new RuntimeException('Voucher could not be verified.');
            }

            $entitlement = $voucher->entitlement_snapshot ?? [];
            $giftItems = $this->giftEntitlements->items($voucher);
            $stockItems = array_map(static fn (array $item): array => [
                'product_id' => $item['product_id'], 'quantity' => $item['quantity'],
            ], $giftItems);
            if ($method === 'pickup' && ! ($entitlement['supports_pickup'] ?? true)) {
                throw new RuntimeException('This gift does not support store pickup.');
            }
            if ($method === 'shipping' && ! ($entitlement['supports_shipping'] ?? true)) {
                throw new RuntimeException('This gift does not support shipping.');
            }

            $targetStoreId = $method === 'pickup'
                ? (int) ($input['store_id'] ?? 0)
                : (int) ($shippingFulfillmentStoreId ?? 0);
            if ($method === 'shipping' && $targetStoreId === 0) {
                // Server-side routing happens only after credential and replay
                // checks. Stock is rechecked under a row lock below.
                $targetStoreId = (int) ($this->giftEntitlements->storesWithStock($stockItems)->first()?->id ?? 0);
            }
            $store = Store::query()
                ->whereKey($targetStoreId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if (! $store) {
                throw new RuntimeException('The selected store is unavailable.');
            }
            if (! $this->giftEntitlements->storeHasStock((int) $store->id, $stockItems, lock: true)) {
                throw new RuntimeException('所选门店缺少这份礼品中的部分商品库存。');
            }

            $address = null;
            if ($method === 'shipping') {
                $address = trim((string) ($input['shipping_address'] ?? ''));
                if ($address === '' || mb_strlen($address) > 500) {
                    throw new RuntimeException('A valid shipping address is required.');
                }
                $decodedAddress = json_decode($address, true);
                if (! is_array($decodedAddress)) {
                    throw new RuntimeException('A structured shipping address is required.');
                }
                foreach (['province', 'city', 'district', 'detail'] as $field) {
                    if (! isset($decodedAddress[$field]) || ! is_string($decodedAddress[$field])
                        || trim($decodedAddress[$field]) === ''
                        || mb_strlen($decodedAddress[$field]) > ($field === 'detail' ? 300 : 40)) {
                        throw new RuntimeException('A complete shipping address is required.');
                    }
                }
                $this->shippingRegions->assertSupported($decodedAddress);
            }

            $orderNo = 'GFT-' . now()->format('Ymd') . '-' . Str::upper(Str::random(16));
            $accessToken = $this->orderTokens->issue();
            $order = RedemptionOrder::query()->create([
                'order_no' => $orderNo,
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $requestFingerprint,
                'access_token_digest' => $accessToken['digest'],
                'access_token_expires_at' => $accessToken['expires_at'],
                'voucher_id' => $voucher->id,
                'product_id' => $giftItems[0]['product_id'],
                'fulfillment_store_id' => $store->id,
                'pickup_store_id' => $method === 'pickup' ? $store->id : null,
                'delivery_method' => $method,
                'recipient_name' => $name,
                'recipient_phone' => $phone,
                'shipping_address' => $address,
                'status' => 'pending_preparation',
            ]);

            foreach ($giftItems as $giftItem) {
                $order->items()->create([
                    'product_id' => $giftItem['product_id'],
                    'product_name_snapshot' => $giftItem['product_name'],
                    'quantity' => $giftItem['quantity'],
                    'unit_price_cents' => $giftItem['unit_price_cents'],
                    'entitlement_snapshot' => $giftItem['entitlement_snapshot'],
                ]);
                $balance = InventoryBalance::query()->where('store_id', $store->id)
                    ->where('product_id', $giftItem['product_id'])->lockForUpdate()->firstOrFail();
                if (($balance->on_hand - $balance->reserved) < $giftItem['quantity']) {
                    throw new RuntimeException('The selected store does not have all items in this gift available.');
                }
                $balance->reserved += $giftItem['quantity'];
                $balance->save();
                InventoryLedger::query()->create([
                    'event_key' => 'reserve-order-' . $order->id . '-' . $giftItem['product_id'],
                    'store_id' => $store->id,
                    'product_id' => $giftItem['product_id'],
                    'event_type' => 'reserve',
                    'delta_on_hand' => 0,
                    'delta_reserved' => $giftItem['quantity'],
                    'reference_type' => 'redemption_order',
                    'reference_id' => $order->id,
                ]);
            }

            $voucher->forceFill([
                'status' => 'locked',
                'current_redemption_order_id' => $order->id,
            ])->save();

            $this->audit->record(
                eventType: 'redemption.created',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: [
                    'order_no' => $orderNo,
                    'voucher_id' => $voucher->id,
                    'delivery_method' => $method,
                    'store_id' => $store->id,
                    'status' => $order->status,
                ],
                storeId: (int) $store->id,
            );

            return [
                'order_no' => $orderNo,
                'status' => $order->status,
                'access_token' => $accessToken['token'],
                'access_token_expires_at' => $accessToken['expires_at']->toIso8601String(),
            ];
        }, attempts: 3);

        if (($result['_voucher_verification_failed'] ?? false) === true) {
            if (isset($result['_voucher_id'])) {
                $voucher = GiftVoucher::query()->find((int) $result['_voucher_id']);
                if ($voucher) $this->voucherAttempts->registerFailure($voucher);
            }
            throw new RuntimeException('Voucher could not be verified.');
        }

        return $result;
    }

    public function quoteShipping(string $orderNo, int $packageWeightGrams, ?int $staffId = null): array
    {
        if ($packageWeightGrams < 1 || $packageWeightGrams > 100000) {
            throw new RuntimeException('Package weight is invalid.');
        }

        return DB::transaction(function () use ($orderNo, $packageWeightGrams, $staffId): array {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->delivery_method !== 'shipping' || $order->status !== 'awaiting_weight') {
                throw new RuntimeException('This order is not waiting for a shipping quote.');
            }

            $voucher = GiftVoucher::query()->findOrFail($order->voucher_id);
            $snapshot = $voucher->entitlement_snapshot ?? [];
            $baseGrams = (int) ($snapshot['shipping_base_weight_grams'] ?? 1000);
            $perKgCents = (int) ($snapshot['shipping_extra_per_kg_cents'] ?? 1000);
            $excessGrams = max(0, $packageWeightGrams - $baseGrams);
            $chargeableKg = $excessGrams === 0 ? 0 : intdiv($excessGrams + 999, 1000);
            $dueCents = $chargeableKg * $perKgCents;

            $order->forceFill([
                'package_weight_grams' => $packageWeightGrams,
                'surcharge_due_cents' => $dueCents,
                'status' => $dueCents > 0 ? 'awaiting_surcharge_payment' : 'ready_to_ship',
            ])->save();

            $this->audit->record(
                eventType: 'redemption.shipping.quoted',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: [
                    'weight_grams' => $packageWeightGrams,
                    'surcharge_due_cents' => $dueCents,
                    'status' => $order->status,
                ],
                staffId: $staffId,
                storeId: (int) $order->fulfillment_store_id,
            );

            return [
                'order_no' => $orderNo,
                'package_weight_grams' => $packageWeightGrams,
                'chargeable_extra_kg' => $chargeableKg,
                'unit_price_cents' => $perKgCents,
                'surcharge_due_cents' => $dueCents,
                'status' => $order->status,
            ];
        }, attempts: 3);
    }

    public function markSurchargePaid(string $orderNo, int $amountCents): void
    {
        // Call only after a signed, verified payment-provider callback.
        DB::transaction(function () use ($orderNo, $amountCents): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'awaiting_surcharge_payment'
                || $amountCents !== (int) $order->surcharge_due_cents) {
                throw new RuntimeException('Surcharge payment does not match the order.');
            }

            $order->forceFill([
                'surcharge_paid_cents' => $amountCents,
                'status' => 'ready_to_ship',
            ])->save();

            $this->audit->record(
                eventType: 'redemption.surcharge.paid',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: ['amount_cents' => $amountCents, 'status' => $order->status],
                storeId: (int) $order->fulfillment_store_id,
            );
        }, attempts: 3);
    }

    public function prepare(string $orderNo, ?int $staffId = null): void
    {
        DB::transaction(function () use ($orderNo, $staffId): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'pending_preparation') {
                throw new RuntimeException('Order cannot be prepared in its current state.');
            }
            if ($order->delivery_method === 'shipping'
                && (int) $order->surcharge_paid_cents !== (int) $order->surcharge_due_cents) {
                throw new RuntimeException('Shipping surcharge must be settled before preparation.');
            }

            $order->forceFill([
                'status' => $order->delivery_method === 'pickup' ? 'ready_for_pickup' : 'awaiting_weight',
                'prepared_at' => now(),
            ])->save();

            $this->audit->record(
                eventType: 'redemption.prepared',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: ['delivery_method' => $order->delivery_method, 'status' => $order->status],
                staffId: $staffId,
                storeId: (int) $order->fulfillment_store_id,
            );

        }, attempts: 3);
    }

    /** Only the recipient authenticated with the order token may receive this secret. */
    public function issuePickupCode(string $orderNo, string $accessToken): string
    {
        return DB::transaction(function () use ($orderNo, $accessToken): string {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if (! $this->orderTokens->matches($order, $accessToken)
                || $order->delivery_method !== 'pickup' || $order->status !== 'ready_for_pickup') {
                throw new RuntimeException('Pickup code cannot be issued.');
            }

            $code = $this->codes->generatePickupCode();
            $version = $this->codes->currentKeyVersion();
            $order->forceFill([
                'pickup_code_digest' => $this->codes->digest($code, $version),
                'pickup_code_key_version' => $version,
            ])->save();
            $this->audit->record(
                eventType: 'redemption.pickup_code.issued',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                storeId: (int) $order->fulfillment_store_id,
            );

            return $code;
        }, attempts: 3);
    }

    public function verifyPickup(string $orderNo, string $pickupCode, ?int $staffId = null): void
    {
        DB::transaction(function () use ($orderNo, $pickupCode, $staffId): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->delivery_method !== 'pickup'
                || $order->status !== 'ready_for_pickup'
                || ! $order->pickup_code_digest
                || ! $this->codes->matches($pickupCode, $order->pickup_code_digest, (int) $order->pickup_code_key_version)) {
                throw new RuntimeException('Pickup code could not be verified.');
            }

            $this->consumeReservedStock($order, $staffId);
            $order->forceFill([
                'status' => 'completed',
                'pickup_code_digest' => null,
                'completed_at' => now(),
            ])->save();
            GiftVoucher::query()->whereKey($order->voucher_id)->update([
                'status' => 'redeemed',
                'redeemed_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record(
                eventType: 'redemption.pickup.completed',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: ['status' => 'completed'],
                staffId: $staffId,
                storeId: (int) $order->fulfillment_store_id,
            );
        }, attempts: 3);
    }

    public function ship(string $orderNo, string $carrierCode, string $trackingNumber, ?int $staffId = null): void
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,32}$/', $carrierCode)
            || ! preg_match('/^[a-zA-Z0-9-]{6,80}$/', $trackingNumber)) {
            throw new RuntimeException('Carrier or tracking number is invalid.');
        }

        DB::transaction(function () use ($orderNo, $carrierCode, $trackingNumber, $staffId): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->delivery_method !== 'shipping'
                || $order->status !== 'ready_to_ship'
                || (int) $order->surcharge_paid_cents !== (int) $order->surcharge_due_cents) {
                throw new RuntimeException('Order is not ready to ship.');
            }

            $this->consumeReservedStock($order, $staffId);
            $order->forceFill([
                'status' => 'shipped',
                'carrier_code' => $carrierCode,
                'tracking_number' => $trackingNumber,
                'shipped_at' => now(),
            ])->save();
            GiftVoucher::query()->whereKey($order->voucher_id)->update([
                'status' => 'redeemed',
                'redeemed_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record(
                eventType: 'redemption.shipped',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: [
                    'status' => 'shipped',
                    'carrier_code' => $carrierCode,
                    'tracking_number' => $trackingNumber,
                ],
                staffId: $staffId,
                storeId: (int) $order->fulfillment_store_id,
            );
        }, attempts: 3);
    }

    public function completeShipment(string $orderNo, ?int $staffId = null): void
    {
        DB::transaction(function () use ($orderNo, $staffId): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->delivery_method !== 'shipping' || $order->status !== 'shipped') {
                throw new RuntimeException('Only a shipped order can be completed.');
            }
            $order->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
            $this->audit->record(
                eventType: 'redemption.delivery.completed',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: ['status' => 'completed'],
                staffId: $staffId,
                storeId: (int) $order->fulfillment_store_id,
            );
        }, attempts: 3);
    }

    public function cancelBeforePreparation(string $orderNo, string $accessToken): void
    {
        DB::transaction(function () use ($orderNo, $accessToken): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if (! $this->orderTokens->matches($order, $accessToken)) {
                throw new RuntimeException('Order could not be verified.');
            }
            if ($order->status !== 'pending_preparation' || $order->prepared_at !== null) {
                throw new RuntimeException('This order can no longer be cancelled online.');
            }

            $this->releaseReservedStock($order, 'cancelled_before_preparation');

            $refundRequired = (int) $order->surcharge_paid_cents > 0;
            $order->forceFill([
                'status' => $refundRequired ? 'cancellation_pending_refund' : 'cancelled',
            ])->save();

            if ($refundRequired) {
                $payment = Payment::query()
                    ->where('redemption_order_id', $order->id)
                    ->where('purpose', 'shipping_surcharge')
                    ->where('status', 'paid')
                    ->lockForUpdate()
                    ->first();
                if (! $payment || (int) $payment->amount_cents !== (int) $order->surcharge_paid_cents) {
                    throw new RuntimeException('A matching paid transaction is required before creating a refund.');
                }
                Refund::query()->firstOrCreate(
                    ['payment_id' => $payment->id, 'redemption_order_id' => $order->id],
                    [
                        'refund_no' => 'RFD-' . now()->format('Ymd') . '-' . Str::upper(Str::random(16)),
                        'amount_cents' => $order->surcharge_paid_cents,
                        'status' => 'pending',
                    ],
                );
            }

            if (! $refundRequired) {
                $this->releaseVoucher($order);
            }
            $this->audit->record(
                eventType: 'redemption.cancelled',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: ['status' => $order->status, 'refund_required' => $refundRequired],
                storeId: (int) $order->fulfillment_store_id,
            );
        }, attempts: 3);
    }

    /** Call only after the payment provider confirms the refund. */
    public function confirmCancellationRefund(string $orderNo): void
    {
        DB::transaction(function () use ($orderNo): void {
            $order = RedemptionOrder::query()->where('order_no', $orderNo)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'cancellation_pending_refund'
                || (int) $order->surcharge_paid_cents < 1) {
                throw new RuntimeException('Order is not awaiting a cancellation refund.');
            }

            $order->forceFill(['status' => 'cancelled'])->save();
            $this->releaseVoucher($order);
            $this->audit->record(
                eventType: 'redemption.cancel.refunded',
                subjectType: 'redemption_order',
                subjectId: (int) $order->id,
                after: ['status' => 'cancelled', 'refund_cents' => $order->surcharge_paid_cents],
                storeId: (int) $order->fulfillment_store_id,
            );
        }, attempts: 3);
    }

    private function consumeReservedStock(RedemptionOrder $order, ?int $staffId): void
    {
        foreach ($this->orderItems($order) as $item) {
            $balance = InventoryBalance::query()->where('store_id', $order->fulfillment_store_id)
                ->where('product_id', $item['product_id'])->lockForUpdate()->firstOrFail();
            $quantity = $item['quantity'];
            if ($balance->reserved < $quantity || $balance->on_hand < $quantity) {
                throw new RuntimeException('Reserved stock is inconsistent.');
            }
            $balance->on_hand -= $quantity;
            $balance->reserved -= $quantity;
            $balance->save();
            InventoryLedger::query()->create([
                'event_key' => 'fulfill-order-' . $order->id . '-' . $item['product_id'],
                'store_id' => $order->fulfillment_store_id,
                'product_id' => $item['product_id'],
                'event_type' => 'fulfill',
                'delta_on_hand' => -$quantity,
                'delta_reserved' => -$quantity,
                'reference_type' => 'redemption_order',
                'reference_id' => $order->id,
                'staff_id' => $staffId,
            ]);
        }
    }

    private function releaseReservedStock(RedemptionOrder $order, string $reasonCode): void
    {
        foreach ($this->orderItems($order) as $item) {
            $balance = InventoryBalance::query()->where('store_id', $order->fulfillment_store_id)
                ->where('product_id', $item['product_id'])->lockForUpdate()->firstOrFail();
            $quantity = $item['quantity'];
            if ($balance->reserved < $quantity) throw new RuntimeException('Reserved stock is inconsistent.');
            $balance->reserved -= $quantity;
            $balance->save();
            InventoryLedger::query()->create([
                'event_key' => 'release-order-' . $order->id . '-' . $item['product_id'],
                'store_id' => $order->fulfillment_store_id,
                'product_id' => $item['product_id'],
                'event_type' => 'release',
                'delta_on_hand' => 0,
                'delta_reserved' => -$quantity,
                'reference_type' => 'redemption_order',
                'reference_id' => $order->id,
                'reason_code' => $reasonCode,
            ]);
        }
    }

    /** @return list<array{product_id:int,quantity:int}> */
    private function orderItems(RedemptionOrder $order): array
    {
        $items = $order->items()->get(['product_id', 'quantity']);
        if ($items->isEmpty()) return [['product_id' => (int) $order->product_id, 'quantity' => 1]];
        return $items->map(static fn ($item): array => ['product_id' => (int) $item->product_id, 'quantity' => (int) $item->quantity])->all();
    }

    private function releaseVoucher(RedemptionOrder $order): void
    {
        $voucher = GiftVoucher::query()->whereKey($order->voucher_id)->lockForUpdate()->firstOrFail();
        $voucher->forceFill([
            'status' => $voucher->expires_at && $voucher->expires_at->isPast() ? 'expired' : 'active',
            'current_redemption_order_id' => null,
        ])->save();
    }
}
