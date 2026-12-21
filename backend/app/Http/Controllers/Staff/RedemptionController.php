<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\RedemptionOrder;
use App\Models\Staff;
use App\Services\RedemptionService;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class RedemptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $input = $request->validate([
            'status' => ['nullable', 'in:pending_preparation,awaiting_weight,awaiting_surcharge_payment,ready_to_ship,ready_for_pickup,shipped,cancellation_pending_refund'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = RedemptionOrder::query()->with(['fulfillmentStore:id,name,code', 'product:id,name', 'items']);
        if (! $staff->canManageAllStores()) {
            $query->where('fulfillment_store_id', $staff->store_id ?? 0);
        }
        if (isset($input['status'])) {
            $query->where('status', $input['status']);
        }

        $orders = $query->orderByDesc('created_at')->paginate(50, ['*'], 'page', (int) ($input['page'] ?? 1));
        $orders->getCollection()->transform(fn (RedemptionOrder $order): array => $this->serializeOrder($order));

        return response()->json(['data' => $orders])->header('Cache-Control', 'no-store, private');
    }

    public function prepare(Request $request, string $orderNo, RedemptionService $redemptions): JsonResponse
    {
        $order = $this->scopedOrder($request, $orderNo);
        try {
            $redemptions->prepare($order->order_no, (int) $request->user()->id);
            return response()->json(['data' => [
                'status' => $order->delivery_method === 'pickup' ? 'ready_for_pickup' : 'awaiting_weight',
            ]])->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
        } catch (RuntimeException) {
            return response()->json(['message' => '订单当前无法开始备货。'], 422);
        }
    }

    public function quote(Request $request, string $orderNo, RedemptionService $redemptions): JsonResponse
    {
        $input = $request->validate(['package_weight_grams' => ['required', 'integer', 'min:1', 'max:100000']]);
        $order = $this->scopedOrder($request, $orderNo);
        try {
            $quote = $redemptions->quoteShipping($order->order_no, (int) $input['package_weight_grams'], (int) $request->user()->id);
            return response()->json(['data' => $quote])->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '订单当前无法计算邮费。'], 422);
        }
    }

    public function verifyPickup(Request $request, string $orderNo, RedemptionService $redemptions): JsonResponse
    {
        $input = $request->validate(['pickup_code' => ['required', 'string', 'regex:/^(?:\d{6}|[A-HJ-NP-Z2-9]{16})$/']]);
        $order = $this->scopedOrder($request, $orderNo);
        try {
            $redemptions->verifyPickup($order->order_no, $input['pickup_code'], (int) $request->user()->id);
            return response()->json(['data' => ['status' => 'completed']])->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '自提码无效或订单当前无法核销。'], 422);
        }
    }

    public function ship(Request $request, string $orderNo, RedemptionService $redemptions): JsonResponse
    {
        $input = $request->validate([
            'carrier_code' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{2,32}$/'],
            'tracking_number' => ['required', 'string', 'regex:/^[a-zA-Z0-9-]{6,80}$/'],
        ]);
        $order = $this->scopedOrder($request, $orderNo);
        try {
            $redemptions->ship($order->order_no, $input['carrier_code'], $input['tracking_number'], (int) $request->user()->id);
            return response()->json(['data' => ['status' => 'shipped']])->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '订单当前无法发货。'], 422);
        }
    }

    public function complete(Request $request, string $orderNo, RedemptionService $redemptions): JsonResponse
    {
        $order = $this->scopedOrder($request, $orderNo);
        try {
            $redemptions->completeShipment($order->order_no, (int) $request->user()->id);
            return response()->json(['data' => ['status' => 'completed']])->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '订单当前无法确认完成。'], 422);
        }
    }

    private function scopedOrder(Request $request, string $orderNo): RedemptionOrder
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $query = RedemptionOrder::query()->with(['fulfillmentStore:id,name,code', 'product:id,name', 'items'])->where('order_no', $orderNo);
        if (! $staff->canManageAllStores()) {
            $query->where('fulfillment_store_id', $staff->store_id ?? 0);
        }
        return $query->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function serializeOrder(RedemptionOrder $order, bool $details = false): array
    {
        $address = null;
        if ($details && $order->shipping_address !== null) {
            $decoded = json_decode($order->shipping_address, true);
            $address = is_array($decoded) ? $decoded : $order->shipping_address;
        }

        return [
            'order_no' => $order->order_no,
            'status' => $order->status,
            'delivery_method' => $order->delivery_method,
            'product_name' => $order->product?->name,
            'items' => $order->items->isEmpty()
                ? [['product_name' => $order->product?->name, 'quantity' => 1]]
                : $order->items->map(static fn ($item): array => ['product_name' => $item->product_name_snapshot, 'quantity' => (int) $item->quantity])->values()->all(),
            'store' => $order->fulfillmentStore ? [
                'code' => $order->fulfillmentStore->code,
                'name' => $order->fulfillmentStore->name,
            ] : null,
            'recipient_name' => $details ? $order->recipient_name : mb_substr($order->recipient_name, 0, 1) . '**',
            'recipient_phone' => $details ? $order->recipient_phone : substr($order->recipient_phone, 0, 3) . '****' . substr($order->recipient_phone, -4),
            'shipping_address' => $address,
            'package_weight_grams' => $order->package_weight_grams,
            'surcharge_due_cents' => $order->surcharge_due_cents,
            'surcharge_paid_cents' => $order->surcharge_paid_cents,
            'carrier_code' => $order->carrier_code,
            'tracking_number' => $order->tracking_number,
            'created_at' => $order->created_at?->toIso8601String(),
        ];
    }

    public function show(Request $request, string $orderNo, AuditService $audit): JsonResponse
    {
        $order = $this->scopedOrder($request, $orderNo);
        // Full contact information is exposed only by an explicit, audited detail request.
        if (in_array($order->status, ['completed', 'cancelled', 'cancellation_pending_refund'], true)) {
            abort(403, '已结束订单的收件资料不在履约查看范围内。');
        }
        if (! $request->user()->hasPermission('orders.contact')) {
            return response()->json(['data' => $this->serializeOrder($order)])->header('Cache-Control', 'no-store, private');
        }
        $audit->record(
            eventType: 'redemption.contact.viewed',
            subjectType: 'redemption_order',
            subjectId: (int) $order->id,
            staffId: (int) $request->user()->id,
            storeId: (int) $order->fulfillment_store_id,
            ipAddress: $request->ip(),
        );
        return response()->json(['data' => $this->serializeOrder($order, true)])->header('Cache-Control', 'no-store, private');
    }
}
