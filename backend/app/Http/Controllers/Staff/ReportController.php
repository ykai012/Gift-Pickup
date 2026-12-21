<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        [$from, $to, $until, $storeId] = app(\App\Services\ReportScope::class)->resolve($request);

        $sales = DB::table('sales')->where('status', 'paid')
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $until);
        if ($storeId !== null) $sales->where('store_id', $storeId);
        $salesSummary = $sales->selectRaw('COUNT(*) as count, COALESCE(SUM(paid_amount_cents), 0) as paid_amount_cents, COALESCE(SUM(discount_cents), 0) as discount_cents')->first();

        $orders = DB::table('redemption_orders')->where('created_at', '>=', $from)->where('created_at', '<', $until);
        if ($storeId !== null) $orders->where('fulfillment_store_id', $storeId);
        $orderStatuses = (clone $orders)->select('status')->selectRaw('COUNT(*) as count')->groupBy('status')->orderBy('status')->get();
        $orderTotals = (clone $orders)->selectRaw('COUNT(*) as count, COALESCE(SUM(surcharge_due_cents), 0) as surcharge_due_cents, COALESCE(SUM(surcharge_paid_cents), 0) as surcharge_paid_cents')->first();

        $vouchers = DB::table('gift_vouchers')
            ->join('sales', 'sales.id', '=', 'gift_vouchers.sale_id')
            ->where('sales.paid_at', '>=', $from)->where('sales.paid_at', '<', $until);
        if ($storeId !== null) $vouchers->where('sales.store_id', $storeId);
        $voucherStatuses = $vouchers->select('gift_vouchers.status')->selectRaw('COUNT(*) as count')
            ->groupBy('gift_vouchers.status')->orderBy('gift_vouchers.status')->get();

        return response()->json(['data' => [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'store_id' => $storeId,
            'sales' => [
                'count' => (int) $salesSummary->count,
                'paid_amount_cents' => (int) $salesSummary->paid_amount_cents,
                'discount_cents' => (int) $salesSummary->discount_cents,
            ],
            'orders' => [
                'count' => (int) $orderTotals->count,
                'surcharge_due_cents' => (int) $orderTotals->surcharge_due_cents,
                'surcharge_paid_cents' => (int) $orderTotals->surcharge_paid_cents,
                'by_status' => $orderStatuses->map(static fn ($row): array => ['status' => $row->status, 'count' => (int) $row->count])->values(),
            ],
            'vouchers' => $voucherStatuses->map(static fn ($row): array => ['status' => $row->status, 'count' => (int) $row->count])->values(),
        ]])->header('Cache-Control', 'no-store, private');
    }
}
