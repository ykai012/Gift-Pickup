<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\ReportScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ExportController extends Controller
{
    public const MAX_ROWS = 10000;

    public function store(Request $request, string $dataset, ReportScope $scope, AuditService $audit): Response
    {
        abort_unless($request->user()->hasPermission('exports.' . $dataset), 403, '无权导出此类数据。');
        $input = $request->validate(['reason' => ['required', 'string', 'min:4', 'max:200']]);
        [$from, $to, $until, $storeId] = $scope->resolve($request);
        abort_if(! $request->user()->canManageAllStores() && $request->filled('store_id') && (int) $request->input('store_id') !== $storeId,
            403, '无权导出其他门店资料。');
        [$headers, $rows] = DB::transaction(function () use ($request, $dataset, $from, $until, $storeId): array {
            if ($dataset === 'summary') {
                $data = app(ReportController::class)->index($request)->getData(true)['data'];
                $rows = [
                    ['销售笔数', $data['sales']['count']], ['销售实收（分）', $data['sales']['paid_amount_cents']],
                    ['销售优惠（分）', $data['sales']['discount_cents']], ['兑换申请数', $data['orders']['count']],
                    ['应补差价（分）', $data['orders']['surcharge_due_cents']], ['已付差价（分）', $data['orders']['surcharge_paid_cents']],
                ];
                foreach ($data['orders']['by_status'] as $row) $rows[] = ['订单状态/' . $row['status'], $row['count']];
                foreach ($data['vouchers'] as $row) $rows[] = ['凭证状态/' . $row['status'], $row['count']];
                return [['统计项', '值'], $rows];
            }
            [$query, $headers] = $this->query($dataset, $from, $until, $storeId);
            $records = $query->limit(self::MAX_ROWS + 1)->get();
            abort_if($records->count() > self::MAX_ROWS, 422, '单次最多导出 10000 行，请缩小日期或门店范围。');
            return [$headers, $records->map(static fn ($row): array => array_values((array) $row))->all()];
        });

        // Entire bounded file is prepared in memory before recording release; no server-side export files.
        $stream = fopen('php://memory', 'w+');
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            foreach ([$headers, ...$rows] as $row) {
                fputcsv($stream, array_map(self::safeCell(...), $row), ',', '"', '', "\r\n");
                abort_if(ftell($stream) > 16 * 1024 * 1024, 422, '导出文件过大，请缩小查询范围。');
            }
            rewind($stream);
            $csv = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
        DB::transaction(function () use ($request, $audit, $dataset, $from, $to, $storeId, $rows, $input): void {
            $metadata = ['staff_id' => (int) $request->user()->id, 'dataset' => $dataset,
                'date_from' => $from->toDateString(), 'date_to' => $to->toDateString(),
                'store_id' => $storeId, 'row_count' => count($rows), 'reason' => $input['reason']];
            $exportId = DB::table('data_exports')->insertGetId([...$metadata, 'created_at' => now(), 'updated_at' => now()]);
            $audit->record('data.exported', 'data_export', $exportId, after: $metadata,
                staffId: (int) $request->user()->id, storeId: $storeId, reasonCode: 'export_' . $dataset, ipAddress: $request->ip());
        });
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $dataset . '-' . $from->toDateString() . '-' . $to->toDateString() . '.csv"',
            'Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $allowed = array_map(static fn (string $key): string => substr($key, 8),
            array_values(array_filter($request->user()->permissions(), static fn (string $key): bool => str_starts_with($key, 'exports.'))));
        abort_if($allowed === [], 403, '无权查看导出记录。');
        $query = DB::table('data_exports')->whereIn('dataset', $allowed);
        if ($request->user()->role !== 'admin') $query->where('staff_id', $request->user()->id);
        if (! $request->user()->canManageAllStores()) $query->where('store_id', $request->user()->store_id ?? 0);
        return response()->json(['data' => $query->orderByDesc('id')->limit(50)->get([
            'id', 'staff_id', 'store_id', 'dataset', 'date_from', 'date_to', 'row_count', 'reason', 'created_at',
        ])])->header('Cache-Control', 'no-store, private');
    }

    public static function safeCell(mixed $value): string
    {
        $text = (string) ($value ?? '');
        // Quotes alone do not prevent spreadsheet formulas. Prefix text with control/formula starts.
        if (preg_match('/^[\x00-\x20]*[=+\-@]|^[\t\r\n]/', $text)) return "'" . $text;
        return $text;
    }

    private function query(string $dataset, mixed $from, mixed $until, ?int $storeId): array
    {
        [$query, $date, $store, $id, $headers] = match ($dataset) {
            'sales' => [DB::table('sales as s')->select('s.sale_no', 's.store_id', 's.status', 's.payment_method', 's.paid_amount_cents', 's.discount_cents', 's.receipt_no', 's.paid_at'),
                's.paid_at', 's.store_id', 's.id', ['销售单号', '门店编号', '状态', '付款方式', '实收（分）', '优惠（分）', '小票号', '收款时间']],
            'orders' => [DB::table('redemption_orders as o')->select('o.order_no', 'o.fulfillment_store_id', 'o.product_id', 'o.delivery_method', 'o.status', 'o.package_weight_grams', 'o.surcharge_due_cents', 'o.surcharge_paid_cents', 'o.carrier_code', 'o.tracking_number', 'o.created_at'),
                'o.created_at', 'o.fulfillment_store_id', 'o.id', ['订单号', '履约门店编号', '商品编号', '交付方式', '状态', '重量（克）', '应补（分）', '已付（分）', '承运商', '运单号', '申请时间']],
            'inventory' => [DB::table('inventory_balances as i')->join('products as p', 'p.id', '=', 'i.product_id')->join('stores as s', 's.id', '=', 'i.store_id')
                ->select('i.store_id', 's.name', 'p.sku', 'p.name as product_name', 'i.on_hand', 'i.reserved')->selectRaw('(i.on_hand - i.reserved) as available'),
                null, 'i.store_id', 'i.id', ['门店编号', '门店名称', '商品编码', '商品名称', '现存', '锁定', '可用']],
            'vouchers' => [DB::table('gift_vouchers as v')->join('sales as s', 's.id', '=', 'v.sale_id')->select('v.public_code', 's.sale_no', 's.store_id', 'v.product_id', 'v.status', 'v.expires_at', 'v.activated_at', 'v.redeemed_at'),
                's.paid_at', 's.store_id', 'v.id', ['公开凭证号', '销售单号', '销售门店编号', '商品编号', '状态', '到期时间', '激活时间', '兑换时间']],
            'payments' => [DB::table('payments as p')->join('redemption_orders as o', 'o.id', '=', 'p.redemption_order_id')
                ->select('p.payment_no', 'o.order_no', 'o.fulfillment_store_id', 'p.provider', 'p.amount_cents', 'p.status', 'p.paid_at', 'p.created_at'),
                'p.created_at', 'o.fulfillment_store_id', 'p.id', ['支付单号', '订单号', '履约门店编号', '渠道', '金额（分）', '状态', '支付时间', '创建时间']],
            'refunds' => [DB::table('refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')->join('redemption_orders as o', 'o.id', '=', 'r.redemption_order_id')
                ->select('r.refund_no', 'p.payment_no', 'o.order_no', 'o.fulfillment_store_id', 'r.amount_cents', 'r.status', 'r.refunded_at', 'r.created_at'),
                'r.created_at', 'o.fulfillment_store_id', 'r.id', ['退款单号', '支付单号', '订单号', '履约门店编号', '退款金额（分）', '状态', '退款时间', '创建时间']],
            default => abort(404),
        };
        if ($date !== null) $query->where($date, '>=', $from)->where($date, '<', $until);
        if ($storeId !== null) $query->where($store, $storeId);
        return [$query->orderBy($id), $headers];
    }
}
