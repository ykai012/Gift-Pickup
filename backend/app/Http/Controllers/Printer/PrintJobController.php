<?php

declare(strict_types=1);

namespace App\Http\Controllers\Printer;

use App\Http\Controllers\Controller;
use App\Models\PrinterDevice;
use App\Models\Sale;
use App\Models\Staff;
use App\Models\VoucherPrintBatch;
use App\Services\SaleVoucherIssuanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PrintJobController extends Controller
{
    public function store(Request $request, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        /** @var PrinterDevice $device */
        $device = $request->attributes->get('printer_device');
        $input = $request->validate([
            'sale_id' => ['required', 'integer', 'min:1'],
            'card_suffix' => ['required', 'string', 'regex:/^\d{8}$/'],
            'staff_id' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:80', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ]);
        $sale = Sale::query()->whereKey($input['sale_id'])->first();
        if (! $sale || (int) $sale->store_id !== (int) $device->store_id) {
            return response()->json(['message' => '销售单不存在或不属于此打印设备。'], 404);
        }
        $staffId = isset($input['staff_id']) ? (int) $input['staff_id'] : null;
        if ($staffId !== null && ! Staff::query()->whereKey($staffId)->where('status', 'active')->where(function ($query) use ($device): void {
            $query->whereNull('store_id')->orWhere('store_id', $device->store_id);
        })->exists()) {
            return response()->json(['message' => '打印操作员不存在或不属于此门店。'], 403);
        }

        try {
            $job = $issuance->preparePrint((int) $sale->id, $staffId, $device->device_id, $input['idempotency_key'], $input['card_suffix']);
            return response()->json(['data' => $job])
                ->header('Cache-Control', 'no-store, private, max-age=0')
                ->header('Pragma', 'no-cache');
        } catch (RuntimeException) {
            return response()->json(['message' => '打印任务无法创建；请勿通过重试重复打印。'], 422);
        }
    }

    public function status(Request $request, string $idempotencyKey): JsonResponse
    {
        /** @var PrinterDevice $device */
        $device = $request->attributes->get('printer_device');
        $batch = VoucherPrintBatch::query()
            ->where('device_id', $device->device_id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if (! $batch) {
            return response()->json(['message' => '打印任务不存在。'], 404);
        }
        return response()->json(['data' => [
            'batch_no' => $batch->batch_no,
            'status' => $batch->status,
            'voucher_count' => $batch->voucher_count,
        ]])->header('Cache-Control', 'no-store, private, max-age=0');
    }

    public function confirm(Request $request, string $batchNo, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        /** @var PrinterDevice $device */
        $device = $request->attributes->get('printer_device');
        try {
            $issuance->markPrinted($batchNo, $device->device_id);
            return response()->json(['data' => ['status' => 'printed']])->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '打印批次无法确认。'], 422);
        }
    }

    public function fail(Request $request, string $batchNo, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        /** @var PrinterDevice $device */
        $device = $request->attributes->get('printer_device');
        $input = $request->validate([
            'outcome' => ['required', 'in:failed,unknown'],
            'reason_code' => ['required', 'in:printer_error,device_timeout,response_lost,operator_cancelled'],
        ]);
        try {
            $issuance->markFailedOrUnknown($batchNo, $device->device_id, $input['outcome'], $input['reason_code']);
            return response()->json(['data' => ['status' => $input['outcome']]])->header('Cache-Control', 'no-store');
        } catch (RuntimeException) {
            return response()->json(['message' => '打印批次无法关闭。'], 422);
        }
    }
}
