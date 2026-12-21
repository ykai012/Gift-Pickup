<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\Staff;
use App\Services\ManualSaleService;
use App\Services\SaleVoucherIssuanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class BrowserPrintController extends Controller
{
    public function index(Request $request, ManualSaleService $salesService): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $query = Sale::query()
            ->with([
                'items',
                'latestPrintBatch',
                'vouchers:id,sale_id,status,preprinted_card_id',
                'vouchers.redemptionOrders:id,voucher_id,status',
            ])
            ->whereIn('status', ['paid', 'cancelled']);
        if (! $staff->canManageAllStores()) $query->where('store_id', $staff->store_id);

        $sales = $query->orderByDesc('paid_at')->orderByDesc('id')->paginate(20);
        return response()->json(['data' => $sales->through(static function (Sale $sale) use ($salesService): array {
            $batch = $sale->latestPrintBatch;
            $reverseBlockReason = $salesService->reversalBlockReason($sale, $sale->vouchers);
            $card = \App\Models\PreprintedCard::query()->where('sale_id', $sale->id)->first();
            return [
                'sale_id' => (int) $sale->id,
                'sale_no' => $sale->sale_no,
                'store_id' => (int) $sale->store_id,
                'status' => $sale->status,
                'receipt_no' => $sale->receipt_no,
                'card_suffix' => $card?->suffix,
                'card_status' => $sale->vouchers->firstWhere('preprinted_card_id', $card?->id)?->status,
                'can_reprint' => $card !== null && $sale->status === 'paid'
                    && $sale->vouchers->contains(fn ($voucher) => (int) $voucher->preprinted_card_id === (int) $card->id && $voucher->status === 'active')
                    && $batch?->status !== 'ready',
                'reversible' => $reverseBlockReason === null,
                'reverse_block_reason' => $reverseBlockReason,
                'paid_amount_cents' => (int) $sale->paid_amount_cents,
                'paid_at' => $sale->paid_at?->toIso8601String(),
                'items' => $sale->items->map(static fn ($item): array => [
                    'product_name' => $item->product_name_snapshot,
                    'quantity' => (int) $item->quantity,
                ])->values(),
                'print_batch' => $batch ? [
                    'batch_no' => $batch->batch_no,
                    'status' => $batch->status,
                    'channel' => str_starts_with((string) $batch->device_id, 'bridge-') ? 'bridge' : 'browser',
                    'voucher_count' => (int) $batch->voucher_count,
                    'created_at' => $batch->created_at?->toIso8601String(),
                ] : null,
            ];
        })])->header('Cache-Control', 'no-store, private');
    }

    public function prepare(Request $request, int $saleId, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $input = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:16', 'max:80', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'card_suffix' => ['required', 'string', 'regex:/^\d{8}$/'],
        ]);
        try {
            $job = $issuance->prepareBridgePrint($saleId, $staff, $input['idempotency_key'], $input['card_suffix']);
            return response()->json(['data' => $job], 201)
                ->header('Cache-Control', 'no-store, private, max-age=0, no-cache')
                ->header('Pragma', 'no-cache')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)
                ->header('Cache-Control', 'no-store, private, max-age=0, no-cache');
        }
    }

    public function payload(Request $request, string $batchNo, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        try {
            return response()->json(['data' => $issuance->consumeBridgePrintPayload($batchNo, $request->user())], 200)
                ->header('Cache-Control', 'no-store, private, max-age=0, no-cache')
                ->header('Pragma', 'no-cache')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (RuntimeException) {
            return response()->json(['message' => '打印内容不存在、已过期或已被领取。'], 422)
                ->header('Cache-Control', 'no-store, private');
        }
    }

    public function confirm(Request $request, string $batchNo, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        try {
            $issuance->markBrowserPrinted($batchNo, $request->user());
            return response()->json(['data' => ['status' => 'printed']])->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException) {
            return response()->json(['message' => '打印批次已过期或无法确认，请作废后重新打印。'], 422)
                ->header('Cache-Control', 'no-store, private');
        }
    }

    public function fail(Request $request, string $batchNo, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        $input = $request->validate([
            'outcome' => ['required', 'in:failed,unknown'],
            'reason_code' => ['required', 'in:printer_error,response_lost,operator_cancelled'],
        ]);
        try {
            $issuance->markBrowserFailedOrUnknown($batchNo, $request->user(), $input['outcome'], $input['reason_code']);
            return response()->json(['data' => ['status' => $input['outcome'], 'codes_voided' => false]])
                ->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException) {
            return response()->json(['message' => '该批次已无法作废，请刷新销售记录确认状态。'], 422)
                ->header('Cache-Control', 'no-store, private');
        }
    }
}
