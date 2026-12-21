<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GiftVoucher;
use App\Models\PrinterDevice;
use App\Models\PreprintedCard;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Staff;
use App\Models\VoucherPrintBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Assigns a preprinted card to a paid sale and prints only its random prefix.
 * Factory secrets are never available to the shop's print channel.
 */
final class SaleVoucherIssuanceService
{
    public function __construct(
        private readonly VoucherCodeService $codes,
        private readonly AuditService $audit,
    )
    {
    }

    /**
     * @return array{batch_no: string, vouchers: list<array{card_prefix: string}>}
     */
    public function preparePrint(
        int $saleId,
        ?int $staffId,
        string $deviceId,
        string $idempotencyKey,
        ?string $cardSuffix = null,
    ): array {
        return $this->prepare($saleId, $staffId, $deviceId, $idempotencyKey, null, $cardSuffix);
    }

    /** @return array{batch_no: string, voucher_count: int} */
    public function prepareBridgePrint(int $saleId, Staff $actor, string $idempotencyKey, ?string $cardSuffix = null): array
    {
        $deviceId = 'bridge-' . $actor->id;
        $job = $this->prepare($saleId, (int) $actor->id, $deviceId, $idempotencyKey, $actor, $cardSuffix);
        try {
            DB::transaction(function () use ($job): void {
                $batch = VoucherPrintBatch::query()->where('batch_no', $job['batch_no'])->lockForUpdate()->firstOrFail();
                if ($batch->status !== 'ready' || $batch->encrypted_print_payload !== null) {
                    throw new RuntimeException('The print batch is no longer available.');
                }
                $batch->forceFill([
                    'encrypted_print_payload' => Crypt::encryptString(json_encode($job['vouchers'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                    'payload_consumed_at' => null,
                ])->saveOrFail();
            }, attempts: 3);
        } catch (\Throwable $exception) {
            try {
                $this->markBrowserFailedOrUnknown($job['batch_no'], $actor, 'failed', 'printer_error');
            } catch (\Throwable) {
                // Keep the original error; unresolved batches remain inactive and require review.
            }
            throw $exception;
        }
        return ['batch_no' => $job['batch_no'], 'voucher_count' => count($job['vouchers'])];
    }

    /** Decrypt once for an already authenticated paired printer, then erase the payload. */
    public function consumeBridgePrintPayload(string $batchNo, Staff $actor): array
    {
        return DB::transaction(function () use ($batchNo, $actor): array {
            $batch = VoucherPrintBatch::query()->where('batch_no', $batchNo)->lockForUpdate()->firstOrFail();
            if ((int) $batch->staff_id !== (int) $actor->id || $batch->device_id !== 'bridge-' . $actor->id || $batch->status !== 'ready'
                || ! $batch->encrypted_print_payload || $batch->created_at->addMinutes(10)->isPast()) {
                throw new RuntimeException('Print payload is unavailable or already consumed.');
            }
            $payload = json_decode(Crypt::decryptString($batch->encrypted_print_payload), true, 512, JSON_THROW_ON_ERROR);
            $batch->forceFill([
                'encrypted_print_payload' => null,
                'payload_consumed_at' => now(),
            ])->save();
            return ['batch_no' => $batch->batch_no, 'vouchers' => $payload];
        }, attempts: 3);
    }

    /** @return array{batch_no: string, vouchers: list<array{card_prefix: string}>} */
    private function prepare(int $saleId, ?int $staffId, string $deviceId, string $idempotencyKey, ?Staff $browserActor, ?string $cardSuffix): array
    {
        if ($cardSuffix === null || ! preg_match('/^\d{8}$/', $cardSuffix)) {
            throw new RuntimeException('请扫描预制卡上的后八位编号。');
        }
        return DB::transaction(function () use ($saleId, $staffId, $deviceId, $idempotencyKey, $browserActor, $cardSuffix): array {
            if ($browserActor === null) $this->lockDevice($deviceId);
            $sale = Sale::query()->whereKey($saleId)->lockForUpdate()->firstOrFail();

            if ($browserActor !== null && ! $browserActor->canManageAllStores() && (int) $browserActor->store_id !== (int) $sale->store_id) {
                throw new RuntimeException('This sale belongs to another store.');
            }
            if ($browserActor === null && (int) $sale->store_id !== (int) PrinterDevice::query()->where('device_id', $deviceId)->value('store_id')) {
                throw new RuntimeException('The printer does not belong to this sale store.');
            }

            if ($sale->status !== 'paid') {
                throw new RuntimeException('Only a paid sale can issue vouchers.');
            }
            if (! Store::query()->whereKey($sale->store_id)->where('status', 'active')->exists()) {
                throw new RuntimeException('销售门店已停用，不能出卡。');
            }

            if ($deviceId === '' || strlen($deviceId) > 80 || $idempotencyKey === '' || strlen($idempotencyKey) > 80) {
                throw new RuntimeException('A valid print channel and idempotency key are required.');
            }

            if (VoucherPrintBatch::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                throw new RuntimeException('This print request was already consumed; do not replay it.');
            }

            $card = PreprintedCard::query()->where('suffix', $cardSuffix)->lockForUpdate()->first();
            if (! $card || (int) $card->store_id !== (int) $sale->store_id
                || ! in_array($card->status, ['stocked', 'assigned'], true)
                || ($card->sale_id !== null && (int) $card->sale_id !== (int) $sale->id)) {
                throw new RuntimeException('预制卡尚未入库、不属于销售门店、已出卡或已作废。');
            }
            $voucher = GiftVoucher::query()->where('sale_id', $sale->id)->where('status', '<>', 'voided')->lockForUpdate()->first();
            if ($voucher && ((int) $voucher->preprinted_card_id !== (int) $card->id
                || ! in_array($voucher->status, ['printing', 'active'], true))) {
                throw new RuntimeException('此销售已关联其他卡片或已进入兑换流程，不能再次出卡。');
            }
            if (VoucherPrintBatch::query()->where('sale_id', $sale->id)->where('status', 'ready')->exists()) {
                throw new RuntimeException('还有待确认的打印任务，请先确认或关闭该任务。');
            }
            if ($card->status === 'assigned' && ! $voucher) {
                throw new RuntimeException('卡片关联异常，请联系管理员处理。');
            }

            $items = $sale->items()->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw new RuntimeException('A sale must contain at least one item before issuing vouchers.');
            }

            $voucherCount = 1;

            $keyVersion = $card->hmac_key_version;
            $batch = VoucherPrintBatch::query()->create([
                'batch_no' => (string) Str::uuid(),
                'sale_id' => $sale->id,
                'staff_id' => $staffId,
                'device_id' => $deviceId,
                'idempotency_key' => $idempotencyKey,
                'status' => 'ready',
                'voucher_count' => $voucherCount,
                'purpose' => $voucher?->status === 'active' ? 'reprint' : 'initial',
            ]);

            $issued = [];
            $giftItems = [];
            $expiryCandidates = [];
            $names = [];
            $supportsPickup = true;
            $supportsShipping = true;
            $shippingBaseWeight = 0;
            foreach ($items as $item) {
                $snapshot = $item->entitlement_snapshot ?? [];
                $validityDays = isset($snapshot['validity_days']) ? (int) $snapshot['validity_days'] : null;
                $baseDate = $sale->paid_at ?? now();
                if ($validityDays !== null && $validityDays > 0) $expiryCandidates[] = $baseDate->copy()->addDays($validityDays);
                $quantity = (int) $item->quantity;
                $name = (string) $item->product_name_snapshot;
                $names[] = $name . ($quantity > 1 ? ' × ' . $quantity : '');
                $supportsPickup = $supportsPickup && (bool) ($snapshot['supports_pickup'] ?? true);
                $supportsShipping = $supportsShipping && (bool) ($snapshot['supports_shipping'] ?? true);
                $shippingBaseWeight += $quantity * (int) ($snapshot['shipping_base_weight_grams'] ?? 1000);
                $giftItems[] = [
                    'product_id' => (int) $item->product_id,
                    'product_name' => $name,
                    'quantity' => $quantity,
                    'unit_price_cents' => (int) $item->unit_price_cents,
                    'entitlement_snapshot' => $snapshot,
                ];
            }

            $productName = implode('、', $names);
            $expiresAt = $expiryCandidates === [] ? null : collect($expiryCandidates)->sortBy(fn ($date) => $date->getTimestamp())->first();
            $prefix = $card->prefix ?? $this->codes->generateCardPart();
            $publicCode = $prefix . $card->suffix;
            if (! $voucher) $voucher = GiftVoucher::query()->create([
                'public_code' => $publicCode,
                'preprinted_card_id' => $card->id,
                'code_digest' => $card->code_digest,
                'hmac_key_version' => $keyVersion,
                'sale_id' => $sale->id,
                'print_batch_id' => $batch->id,
                'product_id' => (int) $giftItems[0]['product_id'],
                'status' => 'printing',
                'entitlement_snapshot' => [
                    'product_name' => $productName,
                    'quantity' => 1,
                    'items' => $giftItems,
                    'supports_pickup' => $supportsPickup,
                    'supports_shipping' => $supportsShipping,
                    'shipping_base_weight_grams' => max(1000, $shippingBaseWeight),
                    'shipping_base_fee_cents' => 2000,
                    'shipping_extra_per_kg_cents' => 1000,
                ],
                'expires_at' => $expiresAt,
            ]);
            else $voucher->forceFill(['print_batch_id' => $batch->id])->save();
            $card->forceFill([
                'prefix' => $prefix, 'sale_id' => $sale->id, 'status' => 'assigned',
                'assigned_at' => $card->assigned_at ?? now(),
            ])->save();
            $issued[] = [
                'card_prefix' => $prefix,
            ];

            $this->audit->record(
                eventType: 'voucher.print.prepared',
                subjectType: 'voucher_print_batch',
                subjectId: (int) $batch->id,
                after: ['sale_id' => $sale->id, 'device_id' => $deviceId, 'voucher_count' => $voucherCount, 'status' => 'ready'],
                staffId: $staffId,
                storeId: (int) $sale->store_id,
            );

            return [
                'batch_no' => $batch->batch_no,
                'vouchers' => $issued,
            ];
        }, attempts: 3);
    }

    public function markBrowserPrinted(string $batchNo, Staff $actor): void
    {
        DB::transaction(function () use ($batchNo, $actor): void {
            $batch = VoucherPrintBatch::query()->where('batch_no', $batchNo)->lockForUpdate()->firstOrFail();
            $this->assertBrowserBatchAccess($batch, $actor);
            if (str_starts_with((string) $batch->device_id, 'browser-')) {
                throw new RuntimeException('Legacy browser print batches cannot be activated.');
            }
            if ($batch->device_id === 'bridge-' . $actor->id && $batch->payload_consumed_at === null) {
                throw new RuntimeException('The local print bridge has not consumed this task.');
            }
            $this->activatePrintedBatch($batch);
        }, attempts: 3);
    }

    private function assertBrowserBatchAccess(VoucherPrintBatch $batch, Staff $actor): void
    {
        if ((int) $batch->staff_id !== (int) $actor->id
            || ! in_array($batch->device_id, ['bridge-' . $actor->id, 'browser-' . $actor->id], true)) {
            throw new RuntimeException('This print batch belongs to another operator.');
        }
        if (! $actor->canManageAllStores() && (int) Sale::query()->whereKey($batch->sale_id)->value('store_id') !== (int) $actor->store_id) {
            throw new RuntimeException('This print batch belongs to another store.');
        }
    }

    private function activatePrintedBatch(VoucherPrintBatch $batch): void
    {
        if ($batch->status === 'printed') return;
        if ($batch->status !== 'ready' || $batch->created_at->addMinutes(10)->isPast()) {
            throw new RuntimeException('Only a current ready print batch can be confirmed.');
        }
        $sale = Sale::query()->whereKey($batch->sale_id)->firstOrFail();
        if ($sale->status !== 'paid') throw new RuntimeException('销售已撤销，不能确认打印。');
        $updated = $batch->purpose === 'reprint'
            ? GiftVoucher::query()->where('print_batch_id', $batch->id)->where('status', '<>', 'voided')->count()
            : GiftVoucher::query()->where('print_batch_id', $batch->id)->where('status', 'printing')->update([
                'status' => 'active', 'activated_at' => now(), 'updated_at' => now(),
            ]);
        if ($updated !== (int) $batch->voucher_count) throw new RuntimeException('Print batch voucher count mismatch.');
        $batch->forceFill(['status' => 'printed', 'printed_at' => now()])->save();
        $this->audit->record('voucher.print.confirmed', 'voucher_print_batch', (int) $batch->id,
            after: ['voucher_count' => $updated, 'status' => 'printed', 'channel' => 'browser'],
            staffId: (int) $batch->staff_id,
            storeId: (int) Sale::query()->whereKey($batch->sale_id)->value('store_id'));
    }

    public function markBrowserFailedOrUnknown(string $batchNo, Staff $actor, string $outcome, string $reasonCode): void
    {
        if (! in_array($outcome, ['failed', 'unknown'], true)
            || ! in_array($reasonCode, ['printer_error', 'response_lost', 'operator_cancelled'], true)) {
            throw new RuntimeException('Unsupported browser print outcome.');
        }
        DB::transaction(function () use ($batchNo, $actor, $outcome, $reasonCode): void {
            $batch = VoucherPrintBatch::query()->where('batch_no', $batchNo)->lockForUpdate()->firstOrFail();
            $this->assertBrowserBatchAccess($batch, $actor);
            if ($batch->status === $outcome && $batch->failure_reason === $reasonCode) return;
            if ($batch->status !== 'ready') throw new RuntimeException('Only a ready print batch can be voided.');
            $voided = GiftVoucher::query()->where('print_batch_id', $batch->id)->whereNull('preprinted_card_id')->where('status', 'printing')->update([
                'status' => 'voided', 'updated_at' => now(),
            ]);
            $batch->forceFill(['status' => $outcome, 'failure_reason' => $reasonCode, 'encrypted_print_payload' => null])->save();
            $this->audit->record('voucher.print.' . $outcome, 'voucher_print_batch', (int) $batch->id,
                after: ['status' => $outcome, 'reason_code' => $reasonCode, 'voided_voucher_count' => $voided, 'channel' => 'browser'],
                staffId: (int) $actor->id,
                storeId: (int) Sale::query()->whereKey($batch->sale_id)->value('store_id'));
        }, attempts: 3);
    }

    public function markPrinted(string $batchNo, string $deviceId): void
    {
        DB::transaction(function () use ($batchNo, $deviceId): void {
            $this->lockDevice($deviceId);
            $batch = VoucherPrintBatch::query()
                ->where('batch_no', $batchNo)
                ->lockForUpdate()
                ->firstOrFail();

            if (! hash_equals($batch->device_id, $deviceId)) {
                throw new RuntimeException('The printer does not own this batch.');
            }
            if ($batch->status === 'printed') {
                return;
            }
            if ($batch->status !== 'ready' || $batch->created_at->addMinutes(10)->isPast()) {
                throw new RuntimeException('Only a ready print batch can be confirmed.');
            }

            $this->activatePrintedBatch($batch);
        }, attempts: 3);
    }

    public function markFailedOrUnknown(string $batchNo, string $deviceId, string $outcome, string $reasonCode): void
    {
        if (! in_array($outcome, ['failed', 'unknown'], true)) {
            throw new RuntimeException('Print outcome must be failed or unknown.');
        }

        if (! in_array($reasonCode, ['printer_error', 'device_timeout', 'response_lost', 'operator_cancelled'], true)) {
            throw new RuntimeException('Unsupported print failure reason.');
        }

        DB::transaction(function () use ($batchNo, $deviceId, $outcome, $reasonCode): void {
            $this->lockDevice($deviceId);
            $batch = VoucherPrintBatch::query()
                ->where('batch_no', $batchNo)
                ->lockForUpdate()
                ->firstOrFail();

            if (! hash_equals($batch->device_id, $deviceId)) {
                throw new RuntimeException('The printer does not own this batch.');
            }
            if ($batch->status === $outcome && $batch->failure_reason === $reasonCode) {
                return;
            }
            if ($batch->status !== 'ready') {
                throw new RuntimeException('Only a ready print batch can be failed or marked unknown.');
            }

            GiftVoucher::query()
                ->where('print_batch_id', $batch->id)
                ->whereNull('preprinted_card_id')
                ->where('status', 'printing')
                ->update([
                    'status' => 'voided',
                    'updated_at' => now(),
                ]);

            $batch->forceFill([
                'status' => $outcome,
                'failure_reason' => $reasonCode,
                'encrypted_print_payload' => null,
            ])->save();

            $this->audit->record(
                eventType: 'voucher.print.' . $outcome,
                subjectType: 'voucher_print_batch',
                subjectId: (int) $batch->id,
                after: ['status' => $outcome, 'reason_code' => $reasonCode],
                storeId: (int) Sale::query()->whereKey($batch->sale_id)->value('store_id'),
            );
        }, attempts: 3);
    }

    public function resolveUnknownByStaff(string $batchNo, int $staffId, string $reasonCode): void
    {
        if ($staffId < 1 || ! in_array($reasonCode, ['card_destroyed_after_inspection', 'no_card_found_after_inspection'], true)) {
            throw new RuntimeException('A valid operator and inspection result are required.');
        }
        DB::transaction(function () use ($batchNo, $staffId, $reasonCode): void {
            $batch = VoucherPrintBatch::query()->where('batch_no', $batchNo)->lockForUpdate()->firstOrFail();
            if ($batch->status !== 'ready') {
                throw new RuntimeException('Only an unresolved print batch can be closed.');
            }
            $voided = GiftVoucher::query()->where('print_batch_id', $batch->id)->whereNull('preprinted_card_id')->where('status', 'printing')->update([
                'status' => 'voided',
                'updated_at' => now(),
            ]);
            $batch->forceFill(['status' => 'unknown', 'failure_reason' => 'operator_inspected', 'encrypted_print_payload' => null])->save();
            $this->audit->record(
                eventType: 'voucher.print.unknown_resolved',
                subjectType: 'voucher_print_batch',
                subjectId: (int) $batch->id,
                after: ['status' => 'unknown', 'reason_code' => $reasonCode, 'voided_voucher_count' => $voided],
                staffId: $staffId,
                storeId: (int) Sale::query()->whereKey($batch->sale_id)->value('store_id'),
                reasonCode: $reasonCode,
            );
        }, attempts: 3);
    }

    private function lockDevice(string $deviceId): PrinterDevice
    {
        $device = PrinterDevice::query()->where('device_id', $deviceId)->firstOrFail();
        $store = Store::query()->whereKey($device->store_id)->lockForUpdate()->firstOrFail();
        $device = PrinterDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
        if ($device->status !== 'active' || $store->status !== 'active') {
            throw new RuntimeException('The printer or store is inactive.');
        }
        return $device;
    }
}
