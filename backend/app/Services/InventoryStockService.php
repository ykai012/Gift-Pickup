<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InventoryBalance;
use App\Models\InventoryLedger;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Adds stock to a store with an immutable ledger entry. */
final class InventoryStockService
{
    public function receive(int $storeId, int $productId, int $quantity, ?int $staffId, string $receiptReference): void
    {
        if ($quantity < 1 || $quantity > 100000 || $receiptReference === '' || strlen($receiptReference) > 80) {
            throw new RuntimeException('Stock receipt details are invalid.');
        }

        DB::transaction(function () use ($storeId, $productId, $quantity, $staffId, $receiptReference): void {
            Store::query()->whereKey($storeId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            Product::query()->whereKey($productId)->where('status', 'active')->lockForUpdate()->firstOrFail();

            InventoryBalance::query()->firstOrCreate(
                ['store_id' => $storeId, 'product_id' => $productId],
                ['on_hand' => 0, 'reserved' => 0],
            );
            $balance = InventoryBalance::query()
                ->where('store_id', $storeId)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->firstOrFail();

            $balance->on_hand += $quantity;
            $balance->save();

            InventoryLedger::query()->create([
                'event_key' => 'receipt-' . hash('sha256', $storeId . ':' . $productId . ':' . $receiptReference),
                'store_id' => $storeId,
                'product_id' => $productId,
                'event_type' => 'receipt',
                'delta_on_hand' => $quantity,
                'delta_reserved' => 0,
                'reference_type' => 'stock_receipt',
                'reference_id' => 0,
                'staff_id' => $staffId,
                'reason_code' => 'manual_receipt',
            ]);
        }, attempts: 3);
    }
}
