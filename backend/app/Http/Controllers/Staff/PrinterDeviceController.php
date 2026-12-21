<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\PrinterDevice;
use App\Models\Staff;
use App\Models\Store;
use App\Services\AuditService;
use App\Services\SaleVoucherIssuanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PrinterDeviceController extends Controller
{
    public function index(): JsonResponse
    {
        $devices = PrinterDevice::query()->with('store:id,name')->orderBy('id')->get()
            ->map(static fn (PrinterDevice $device): array => [
                'device_id' => $device->device_id,
                'store_id' => $device->store_id,
                'store_name' => $device->store?->name,
                'status' => $device->status,
                'last_used_at' => $device->last_used_at?->toIso8601String(),
            ]);
        return response()->json(['data' => $devices])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditService $audit): JsonResponse
    {
        $input = $request->validate([
            'device_id' => ['required', 'string', 'min:3', 'max:80', 'regex:/^[A-Za-z0-9._:-]+$/', 'unique:printer_devices,device_id'],
            'store_id' => ['required', 'integer', 'min:1', 'exists:stores,id'],
        ]);
        if (! Store::query()->whereKey($input['store_id'])->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['store_id' => '打印设备必须绑定启用门店。']);
        }

        $secret = bin2hex(random_bytes(32));
        $device = PrinterDevice::query()->create([
            'device_id' => $input['device_id'],
            'store_id' => (int) $input['store_id'],
            'secret_digest' => hash('sha256', $secret),
            'status' => 'active',
        ]);
        /** @var Staff $actor */
        $actor = $request->user();
        $audit->record('printer.device.created', 'printer_device', (int) $device->id,
            after: ['device_id' => $device->device_id, 'store_id' => $device->store_id],
            staffId: (int) $actor->id, storeId: (int) $device->store_id, ipAddress: $request->ip());

        return response()->json(['data' => [
            'device_id' => $device->device_id,
            'store_id' => $device->store_id,
            'secret' => $secret,
        ]], 201)->header('Cache-Control', 'no-store, private, max-age=0')->header('Pragma', 'no-cache');
    }

    public function update(Request $request, string $deviceId, AuditService $audit): JsonResponse
    {
        $input = $request->validate(['status' => ['required', 'in:active,inactive']]);
        $device = PrinterDevice::query()->where('device_id', $deviceId)->firstOrFail();
        if ($input['status'] === 'active' && ! Store::query()->whereKey($device->store_id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['status' => '所属门店未启用，不能启用打印设备。']);
        }
        $before = $device->status;
        $device->forceFill(['status' => $input['status']])->save();
        /** @var Staff $actor */
        $actor = $request->user();
        $audit->record('printer.device.status_changed', 'printer_device', (int) $device->id,
            before: ['status' => $before], after: ['status' => $device->status, 'device_id' => $device->device_id],
            staffId: (int) $actor->id, storeId: (int) $device->store_id, ipAddress: $request->ip());
        return response()->json(['data' => ['device_id' => $device->device_id, 'status' => $device->status]])
            ->header('Cache-Control', 'no-store, private');
    }

    public function rotate(Request $request, string $deviceId, AuditService $audit): JsonResponse
    {
        $device = PrinterDevice::query()->where('device_id', $deviceId)->firstOrFail();
        if ($device->status !== 'active' || ! Store::query()->whereKey($device->store_id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['device_id' => '只有绑定启用门店的有效设备才能轮换密钥。']);
        }
        $secret = bin2hex(random_bytes(32));
        $device->forceFill(['secret_digest' => hash('sha256', $secret)])->save();
        /** @var Staff $actor */
        $actor = $request->user();
        $audit->record('printer.device.secret_rotated', 'printer_device', (int) $device->id,
            after: ['device_id' => $device->device_id], staffId: (int) $actor->id,
            storeId: (int) $device->store_id, ipAddress: $request->ip());
        return response()->json(['data' => ['device_id' => $device->device_id, 'secret' => $secret]])
            ->header('Cache-Control', 'no-store, private, max-age=0')->header('Pragma', 'no-cache');
    }

    public function resolveBatch(Request $request, string $batchNo, SaleVoucherIssuanceService $issuance): JsonResponse
    {
        $input = $request->validate([
            'reason_code' => ['required', 'in:card_destroyed_after_inspection,no_card_found_after_inspection'],
        ]);
        try {
            $issuance->resolveUnknownByStaff($batchNo, (int) $request->user()->id, $input['reason_code']);
            $hasPreprinted = \App\Models\GiftVoucher::query()->where('print_batch_id',
                \App\Models\VoucherPrintBatch::query()->where('batch_no', $batchNo)->value('id'))->whereNotNull('preprinted_card_id')->exists();
            return response()->json(['data' => ['status' => 'unknown', 'codes_voided' => ! $hasPreprinted]])
                ->header('Cache-Control', 'no-store, private');
        } catch (\RuntimeException) {
            return response()->json(['message' => '打印批次当前无法关闭。'], 422);
        }
    }
}
