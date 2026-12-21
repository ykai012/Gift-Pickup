<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Store;
use App\Models\GiftVoucher;
use App\Models\Staff;
use App\Models\VoucherPrintBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/** Records a manually entered, already collected in-store sale. */
final class ManualSaleService
{
    private const PAYMENT_METHODS = ['cash', 'wechat_offline', 'alipay_offline', 'bank_card', 'other'];

    public function __construct(
        private readonly AuditService $audit,
        private readonly SalesPolicyService $policy,
    )
    {
    }

    /**
     * @param list<array{product_id: int, quantity: int}> $lines
     */
    public function recordPaidSale(
        int $storeId,
        ?int $staffId,
        string $paymentMethod,
        array $lines,
        ?string $receiptNo = null,
        ?int $paidAmountCents = null,
    ): Sale {
        $receiptNo = $receiptNo === null ? null : trim($receiptNo);
        if ($receiptNo === '') $receiptNo = null;
        if ($storeId < 1 || ($receiptNo !== null && mb_strlen($receiptNo) > 80)) {
            throw new InvalidArgumentException('Invalid store or receipt number.');
        }
        if (($this->policy->current()['receipt_required'] ?? true) && $receiptNo === null) {
            throw new InvalidArgumentException('小票号为必填项，请填写后再登记销售。');
        }

        if (! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new InvalidArgumentException('Unsupported offline payment method.');
        }

        if ($lines === [] || count($lines) > 50) {
            throw new InvalidArgumentException('A sale must contain between 1 and 50 product lines.');
        }

        $quantities = [];
        foreach ($lines as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $quantity = (int) ($line['quantity'] ?? 0);

            if ($productId < 1 || $quantity < 1 || $quantity > 200) {
                throw new InvalidArgumentException('Each line requires a valid product and quantity.');
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
        }

        if (array_sum($quantities) > 200) {
            throw new InvalidArgumentException('一份礼品不能超过 200 件商品。');
        }

        try {
            return DB::transaction(function () use ($storeId, $staffId, $paymentMethod, $quantities, $receiptNo, $paidAmountCents): Sale {
            Store::query()
                ->whereKey($storeId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();

            $products = Product::query()
                ->whereIn('id', array_keys($quantities))
                ->where('status', 'active')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== count($quantities)) {
                throw new InvalidArgumentException('One or more products are unavailable.');
            }

            $normalizedReceiptNo = $receiptNo === null ? null : mb_strtolower($receiptNo);
            if ($normalizedReceiptNo !== null && Sale::query()
                ->where('status', '<>', 'cancelled')
                ->whereNotNull('receipt_no')
                ->whereRaw('LOWER(TRIM(receipt_no)) = ?', [$normalizedReceiptNo])
                ->exists()) {
                throw new InvalidArgumentException('小票号已用于其他销售，请核对小票号。');
            }
            $receiptKey = $normalizedReceiptNo === null ? null : hash('sha256', $normalizedReceiptNo);
            if ($receiptKey !== null && Sale::query()->where('receipt_no_key', $receiptKey)->exists()) {
                throw new InvalidArgumentException('小票号已用于其他销售，请核对小票号。');
            }

            $totalCents = 0;
            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);
                $totalCents += (int) $product->price_cents * $quantity;
            }

            $paidAmountCents ??= $totalCents;
            if ($paidAmountCents < 0 || $paidAmountCents > $totalCents) {
                throw new InvalidArgumentException('The recorded amount must be between zero and the listed total.');
            }

            $sale = Sale::query()->create([
                'sale_no' => 'SALE-' . now()->format('Ymd') . '-' . Str::upper(Str::random(12)),
                'store_id' => $storeId,
                'staff_id' => $staffId,
                'status' => 'paid',
                'payment_method' => $paymentMethod,
                'discount_cents' => $totalCents - $paidAmountCents,
                'paid_amount_cents' => $paidAmountCents,
                'receipt_no' => $receiptNo,
                'receipt_no_key' => $receiptKey,
                'paid_at' => now(),
            ]);

            foreach ($quantities as $productId => $quantity) {
                /** @var Product $product */
                $product = $products->get($productId);
                $snapshot = [
                    'validity_days' => $product->validity_days,
                    'supports_pickup' => $product->supports_pickup,
                    'supports_shipping' => $product->supports_shipping,
                    'shipping_base_weight_grams' => 1000,
                    'shipping_base_fee_cents' => 2000,
                    'shipping_extra_per_kg_cents' => 1000,
                ];

                SaleItem::query()->create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'product_name_snapshot' => $product->name,
                    'unit_price_cents' => $product->price_cents,
                    'quantity' => $quantity,
                    'entitlement_snapshot' => $snapshot,
                ]);
            }

            $this->audit->record(
                eventType: 'sale.paid.recorded',
                subjectType: 'sale',
                subjectId: (int) $sale->id,
                after: [
                    'sale_no' => $sale->sale_no,
                    'store_id' => $storeId,
                    'paid_amount_cents' => $paidAmountCents,
                    'discount_cents' => $totalCents - $paidAmountCents,
                ],
                staffId: $staffId,
                storeId: $storeId,
            );

            return $sale->load('items');
            }, attempts: 3);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'receipt_no_key')) {
                throw new InvalidArgumentException('小票号已用于其他销售，请核对小票号。');
            }
            throw $exception;
        }
    }

    /**
     * Shared by the sales list and the locked reversal path so the operator
     * interface never offers a reversal that the server would reject.
     *
     * @param iterable<GiftVoucher> $vouchers
     */
    public function reversalBlockReason(Sale $sale, iterable $vouchers): ?string
    {
        if ($sale->status === 'cancelled') return '销售已撤销。';
        if ($sale->status !== 'paid') return '只有未撤销的销售可以回退。';

        foreach ($vouchers as $voucher) {
            if (! in_array($voucher->status, ['printing', 'active', 'voided'], true)) {
                return '礼品已进入兑换或履约流程，不能撤销销售。';
            }
            $hasOpenOrder = $voucher->relationLoaded('redemptionOrders')
                ? $voucher->redemptionOrders->contains(static fn ($order): bool => $order->status !== 'cancelled')
                : $voucher->redemptionOrders()->where('status', '<>', 'cancelled')->exists();
            if ($hasOpenOrder) {
                return '礼品存在未结束的兑换订单，不能撤销销售。';
            }
        }

        return null;
    }

    public function reverse(int $saleId, Staff $actor, string $reason): void
    {
        if (mb_strlen($reason) < 4 || mb_strlen($reason) > 240) {
            throw new InvalidArgumentException('请填写至少 4 个字的撤销原因。');
        }

        DB::transaction(function () use ($saleId, $actor, $reason): void {
            $sale = Sale::query()->whereKey($saleId)->lockForUpdate()->firstOrFail();
            if (! $actor->canManageAllStores() && (int) $actor->store_id !== (int) $sale->store_id) {
                throw new AuthorizationException('无权撤销其他门店的销售。');
            }
            if ($sale->status !== 'paid') throw new InvalidArgumentException('只有未撤销的销售可以回退。');

            $vouchers = GiftVoucher::query()->where('sale_id', $sale->id)->lockForUpdate()->get();
            $blocked = $this->reversalBlockReason($sale, $vouchers->load('redemptionOrders:id,voucher_id,status'));
            if ($blocked !== null) {
                throw new InvalidArgumentException($blocked);
            }
            $voucherIds = $vouchers->pluck('id');

            $readyBatches = VoucherPrintBatch::query()->where('sale_id', $sale->id)
                ->where('status', 'ready')->lockForUpdate()->get();
            $before = ['status' => $sale->status, 'receipt_no' => $sale->receipt_no, 'voucher_count' => $vouchers->count()];
            GiftVoucher::query()->whereIn('id', $voucherIds)->whereIn('status', ['printing', 'active'])->update([
                'status' => 'voided', 'current_redemption_order_id' => null, 'updated_at' => now(),
            ]);
            foreach ($readyBatches as $batch) {
                $batch->forceFill([
                    'status' => 'unknown',
                    'failure_reason' => 'sale_reversed',
                    'encrypted_print_payload' => null,
                ])->save();
            }
            \App\Models\PreprintedCard::query()->where('sale_id', $sale->id)->update([
                'status' => 'voided', 'void_reason' => '销售撤销：' . mb_substr($reason, 0, 200), 'updated_at' => now(),
            ]);
            $sale->forceFill(['status' => 'cancelled', 'receipt_no_key' => null])->save();
            $this->audit->record(
                'sale.reversed', 'sale', (int) $sale->id,
                before: $before,
                after: ['status' => 'cancelled', 'voided_voucher_count' => $vouchers->whereIn('status', ['printing', 'active'])->count()],
                staffId: (int) $actor->id,
                storeId: (int) $sale->store_id,
                reasonCode: 'operator_correction',
                reasonText: $reason,
            );
        }, attempts: 3);
    }
}
