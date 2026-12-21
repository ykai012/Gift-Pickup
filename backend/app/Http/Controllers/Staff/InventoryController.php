<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\InventoryBalance;
use App\Models\Staff;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InventoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $query = InventoryBalance::query()
            ->join('stores', 'stores.id', '=', 'inventory_balances.store_id')
            ->join('products', 'products.id', '=', 'inventory_balances.product_id')
            ->select([
                'inventory_balances.store_id',
                'stores.name as store_name',
                'inventory_balances.product_id',
                'products.name as product_name',
                'inventory_balances.on_hand',
                'inventory_balances.reserved',
            ]);

        if (! $staff->canManageAllStores()) {
            $query->where('inventory_balances.store_id', $staff->store_id);
        }

        return response()->json(['data' => $query->orderBy('stores.name')->orderBy('products.name')->get()]);
    }

    public function receive(Request $request, InventoryStockService $stock): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $input = $request->validate([
            'store_id' => ['required', 'integer', 'min:1'],
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'receipt_reference' => ['required', 'string', 'min:4', 'max:80'],
        ]);

        if (! $staff->canManageAllStores() && (int) $staff->store_id !== (int) $input['store_id']) {
            return response()->json(['message' => '无权操作其他门店库存。'], 403);
        }

        $stock->receive(
            (int) $input['store_id'],
            (int) $input['product_id'],
            (int) $input['quantity'],
            (int) $staff->id,
            $input['receipt_reference'],
        );

        return response()->json(['message' => '库存已入库。'], 201);
    }
}
