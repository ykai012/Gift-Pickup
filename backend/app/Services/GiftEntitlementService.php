<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GiftVoucher;
use App\Models\InventoryBalance;
use App\Models\Store;
use Illuminate\Support\Collection;

final class GiftEntitlementService
{
    /** @return list<array{product_id:int,product_name:string,quantity:int,unit_price_cents:int,entitlement_snapshot:array}> */
    public function items(GiftVoucher $voucher): array
    {
        $snapshot = $voucher->entitlement_snapshot ?? [];
        $items = $snapshot['items'] ?? null;
        if (! is_array($items) || $items === []) {
            return [[
                'product_id' => (int) $voucher->product_id,
                'product_name' => (string) ($snapshot['product_name'] ?? '礼品'),
                'quantity' => max(1, (int) ($snapshot['quantity'] ?? 1)),
                'unit_price_cents' => 0,
                'entitlement_snapshot' => $snapshot,
            ]];
        }

        $normalized = array_values(array_map(static fn (array $item): array => [
            'product_id' => (int) ($item['product_id'] ?? $voucher->product_id),
            'product_name' => (string) ($item['product_name'] ?? '礼品'),
            'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            'unit_price_cents' => max(0, (int) ($item['unit_price_cents'] ?? 0)),
            'entitlement_snapshot' => is_array($item['entitlement_snapshot'] ?? null) ? $item['entitlement_snapshot'] : [],
        ], array_filter($items, 'is_array')));
        return $normalized !== [] ? $normalized : [[
            'product_id' => (int) $voucher->product_id,
            'product_name' => (string) ($snapshot['product_name'] ?? '礼品'),
            'quantity' => max(1, (int) ($snapshot['quantity'] ?? 1)),
            'unit_price_cents' => 0,
            'entitlement_snapshot' => $snapshot,
        ]];
    }

    /** @param list<array{product_id:int,quantity:int}> $items @return Collection<int,Store> */
    public function storesWithStock(array $items): Collection
    {
        if ($items === []) return collect();
        $eligible = null;
        foreach ($items as $item) {
            $ids = InventoryBalance::query()
                ->where('product_id', $item['product_id'])
                ->whereRaw('(on_hand - reserved) >= ?', [$item['quantity']])
                ->pluck('store_id')->map(static fn ($id): int => (int) $id)->all();
            $eligible = $eligible === null ? $ids : array_values(array_intersect($eligible, $ids));
            if ($eligible === []) return collect();
        }
        return Store::query()->whereIn('id', $eligible ?? [])->where('status', 'active')->orderBy('name')->get();
    }

    /** @param list<array{product_id:int,quantity:int}> $items */
    public function storeHasStock(int $storeId, array $items, bool $lock = false): bool
    {
        foreach ($items as $item) {
            $query = InventoryBalance::query()->where('store_id', $storeId)->where('product_id', $item['product_id']);
            if ($lock) $query->lockForUpdate();
            $balance = $query->first();
            if (! $balance || ((int) $balance->on_hand - (int) $balance->reserved) < (int) $item['quantity']) return false;
        }
        return true;
    }
}
