<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\Store;
use App\Models\RedemptionOrder;
use App\Models\PrinterDevice;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StoreController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $query = Store::query()->orderBy('name');
        if (! $staff->canManageAllStores()) {
            $query->whereKey($staff->store_id ?? 0);
        }
        return response()->json(['data' => $query->get()])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, AuditService $audit): JsonResponse
    {
        abort_unless($request->user()->canManageAllStores(), 403, '仅总部角色可新增门店。');
        $input = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{2,32}$/', 'unique:stores,code'],
            ...$this->rules(),
        ]);
        $store = DB::transaction(function () use ($input, $request, $audit): Store {
            $store = Store::query()->create([...$input, 'status' => 'active']);
            $audit->record('store.created', 'store', (int) $store->id,
                after: ['code' => $store->code, 'name' => $store->name, 'status' => $store->status],
                staffId: (int) $request->user()->id, storeId: (int) $store->id);
            return $store;
        });
        return response()->json(['data' => $store], 201);
    }

    public function update(Request $request, int $storeId, AuditService $audit): JsonResponse
    {
        abort_unless($request->user()->canManageAllStores(), 403, '仅总部角色可维护门店。');
        $input = $request->validate([...$this->rules(), 'status' => ['required', 'in:active,inactive']]);
        $store = DB::transaction(function () use ($input, $storeId, $request, $audit): Store {
            $store = Store::query()->whereKey($storeId)->lockForUpdate()->firstOrFail();
            if ($store->status === 'active' && $input['status'] === 'inactive'
                && RedemptionOrder::query()->where('fulfillment_store_id', $store->id)
                    ->whereIn('status', ['pending_preparation', 'awaiting_weight', 'awaiting_surcharge_payment', 'ready_to_ship', 'ready_for_pickup', 'shipped', 'cancellation_pending_refund'])
                    ->exists()) {
                abort(422, '门店仍有待履约订单，请先处理完毕后再停用。');
            }
            $before = ['name' => $store->name, 'status' => $store->status];
            $store->fill($input)->save();
            if ($before['status'] === 'active' && $store->status === 'inactive') {
                Staff::query()->where('store_id', $store->id)->get()->each(
                    static fn (Staff $staff) => $staff->tokens()->delete(),
                );
                PrinterDevice::query()->where('store_id', $store->id)->update(['status' => 'inactive', 'updated_at' => now()]);
            }
            $audit->record('store.updated', 'store', (int) $store->id,
                before: $before, after: ['name' => $store->name, 'status' => $store->status],
                staffId: (int) $request->user()->id, storeId: (int) $store->id);
            return $store;
        });
        return response()->json(['data' => $store]);
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'province' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:40'],
            'district' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:300'],
            'phone' => ['nullable', 'string', 'max:40'],
            'opening_hours' => ['nullable', 'string', 'max:120'],
        ];
    }
}
