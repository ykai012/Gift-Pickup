<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PreprintedCard;
use App\Models\Staff;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PreprintedCardService
{
    public function __construct(private readonly VoucherCodeService $codes, private readonly AuditService $audit) {}

    /** Factory-only plaintext export. Never log, cache, or include in ordinary card listings. */
    public function generate(int $quantity, string $requestKey, Staff $actor): array
    {
        if ($quantity < 1 || $quantity > 5000 || ! preg_match('/^[A-Za-z0-9._:-]{16,80}$/', $requestKey)) {
            throw new RuntimeException('批次数量应为 1 至 5000 张。');
        }
        return DB::transaction(function () use ($quantity, $requestKey, $actor): array {
            // Serialize suffix allocation across batches, with the unique index as the final guard.
            Staff::query()->orderBy('id')->lockForUpdate()->firstOrFail();
            if (DB::table('preprinted_card_batches')->where('request_key', $requestKey)->exists()) {
                throw new RuntimeException('此批次已生成，不能重复下载卡密。请查看批次记录。');
            }
            $batchNo = 'CARD-' . now()->format('Ymd') . '-' . Str::upper(Str::random(10));
            $batchId = DB::table('preprinted_card_batches')->insertGetId([
                'batch_no' => $batchNo, 'request_key' => $requestKey, 'quantity' => $quantity,
                'staff_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $version = $this->codes->currentKeyVersion();
            $rows = [];
            for ($i = 0; $i < $quantity; $i++) {
                do { $suffix = $this->codes->generateCardPart(); }
                while (PreprintedCard::query()->where('suffix', $suffix)->exists());
                $secret = $this->codes->generateFactorySecret();
                PreprintedCard::query()->create([
                    'batch_id' => $batchId, 'suffix' => $suffix,
                    'code_digest' => $this->codes->digest($secret, $version, $suffix),
                    'hmac_key_version' => $version, 'status' => 'awaiting_receipt',
                ]);
                $rows[] = ['batch_no' => $batchNo, 'suffix' => $suffix, 'secret_code' => $secret];
            }
            $this->audit->record('cards.batch.generated', 'preprinted_card_batch', $batchId,
                after: ['batch_no' => $batchNo, 'quantity' => $quantity], staffId: (int) $actor->id);
            return ['batch_no' => $batchNo, 'rows' => $rows];
        }, attempts: 3);
    }

    public function receive(string $suffix, int $storeId, Staff $actor, ?int $batchId = null): PreprintedCard
    {
        return DB::transaction(function () use ($suffix, $storeId, $actor, $batchId): PreprintedCard {
            if (! $actor->canManageAllStores() && (int) $actor->store_id !== $storeId) {
                throw new RuntimeException('只能为本门店接收卡片。');
            }
            Store::query()->whereKey($storeId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $card = PreprintedCard::query()->where('suffix', $suffix)->lockForUpdate()->first();
            if (! $card) throw new RuntimeException('未找到此后八位编号，请核对工厂条码。');
            if ($batchId !== null && (int) $card->batch_id !== $batchId) {
                throw new RuntimeException('此卡不属于所选工厂批次。');
            }
            if ($card->status === 'stocked' && (int) $card->store_id === $storeId) {
                $card->setAttribute('already_received', true);
                return $card;
            }
            if ($card->status !== 'awaiting_receipt') throw new RuntimeException('此卡已入库、已出卡或已作废，不能重复入库。');
            $card->forceFill(['status' => 'stocked', 'store_id' => $storeId, 'received_at' => now()])->save();
            $card->setAttribute('already_received', false);
            $this->audit->record('cards.received', 'preprinted_card', (int) $card->id,
                after: ['suffix' => $suffix, 'status' => 'stocked'], staffId: (int) $actor->id, storeId: $storeId);
            return $card;
        }, attempts: 3);
    }

    /**
     * Inspect or receive a suffix-only manifest for one factory batch.
     * The manifest must never contain factory secrets.
     *
     * @param list<string> $suffixes
     * @return array<string, mixed>
     */
    public function receiveManifest(array $suffixes, int $batchId, int $storeId, Staff $actor, bool $commit = false): array
    {
        if ($suffixes === [] || count($suffixes) > 5000 || $batchId < 1 || $storeId < 1) {
            throw new RuntimeException('批量入库清单不能为空，且最多包含 5000 张卡。');
        }

        $providedCount = count($suffixes);
        $suffixes = array_values(array_unique(array_map(static fn ($suffix): string => (string) $suffix, $suffixes)));
        $inputDuplicateCount = $providedCount - count($suffixes);
        if (count($suffixes) > 5000 || count(array_filter($suffixes, static fn (string $suffix): bool => preg_match('/^\d{8}$/', $suffix) !== 1)) > 0) {
            throw new RuntimeException('批量入库清单只能包含八位数字后八位编号。');
        }

        $work = function () use ($suffixes, $batchId, $storeId, $actor, $commit): array {
            if (! $actor->canManageAllStores() && (int) $actor->store_id !== $storeId) {
                throw new RuntimeException('只能为本门店接收卡片。');
            }
            Store::query()->whereKey($storeId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $batch = DB::table('preprinted_card_batches')->where('id', $batchId)->first();
            if (! $batch) throw new RuntimeException('未找到所选工厂批次。');

            $query = PreprintedCard::query()->where('batch_id', $batchId)->whereIn('suffix', $suffixes);
            if ($commit) $query->lockForUpdate();
            $cards = $query->get()->keyBy('suffix');
            $newSuffixes = [];
            $duplicateSuffixes = [];
            $errors = [];

            foreach ($suffixes as $suffix) {
                $card = $cards->get($suffix);
                if (! $card) {
                    $errors[] = ['suffix' => $suffix, 'reason' => 'not_in_batch', 'message' => '编号不属于所选批次'];
                    continue;
                }
                if ($card->status === 'stocked' && (int) $card->store_id === $storeId) {
                    $duplicateSuffixes[] = $suffix;
                    continue;
                }
                if ($card->status !== 'awaiting_receipt') {
                    $errors[] = ['suffix' => $suffix, 'reason' => 'invalid_status', 'message' => '卡片已入库、已出卡或已作废'];
                    continue;
                }
                if ($card->store_id !== null) {
                    $errors[] = ['suffix' => $suffix, 'reason' => 'other_store', 'message' => '卡片已分配到其他门店'];
                    continue;
                }
                $newSuffixes[] = $suffix;
            }

            if ($commit && $newSuffixes !== []) {
                $now = now();
                PreprintedCard::query()->where('batch_id', $batchId)->whereIn('suffix', $newSuffixes)->update([
                    'status' => 'stocked', 'store_id' => $storeId, 'received_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($newSuffixes as $suffix) {
                    $card = $cards->get($suffix);
                    $this->audit->record('cards.received', 'preprinted_card', (int) $card->id,
                        after: ['suffix' => $suffix, 'status' => 'stocked', 'batch_id' => $batchId],
                        staffId: (int) $actor->id, storeId: $storeId);
                }
            }

            $counts = PreprintedCard::query()->where('batch_id', $batchId)
                ->selectRaw('status, COUNT(*) AS quantity')->groupBy('status')->get()
                ->mapWithKeys(static fn ($row): array => [(string) $row->status => (int) $row->quantity])->all();
            $submitted = array_fill_keys($suffixes, true);
            $missingQuery = PreprintedCard::query()->where('batch_id', $batchId)->where('status', 'awaiting_receipt');
            $missingCount = (clone $missingQuery)->whereNotIn('suffix', array_keys($submitted))->count();
            $missingSuffixes = $missingQuery->whereNotIn('suffix', array_keys($submitted))->orderBy('id')->limit(100)->pluck('suffix')->values()->all();

            return [
                'committed' => $commit,
                'batch_id' => $batchId,
                'batch_no' => $batch->batch_no,
                'batch_total' => (int) $batch->quantity,
                'submitted_count' => $providedCount,
                'new_count' => count($newSuffixes),
                'duplicate_count' => count($duplicateSuffixes) + $inputDuplicateCount,
                'error_count' => count($errors),
                'duplicate_suffixes' => array_slice($duplicateSuffixes, 0, 100),
                'errors' => array_slice($errors, 0, 100),
                'missing_count' => $missingCount,
                'missing_suffixes' => $missingSuffixes,
                'counts' => $counts,
            ];
        };

        return $commit ? DB::transaction($work, attempts: 3) : $work();
    }

    public function retireBatch(int $batchId, Staff $actor, string $reason): array
    {
        return DB::transaction(function () use ($batchId, $actor, $reason): array {
            DB::table('preprinted_card_batches')->where('id', $batchId)->lockForUpdate()->firstOrFail();
            $cards = PreprintedCard::query()->where('batch_id', $batchId)
                ->whereIn('status', ['awaiting_receipt', 'stocked'])->orderBy('id')->lockForUpdate()->get();
            PreprintedCard::query()->whereIn('id', $cards->pluck('id'))->update([
                'status' => 'voided', 'void_reason' => $reason, 'updated_at' => now(),
            ]);
            $this->audit->record('cards.batch.retired', 'preprinted_card_batch', $batchId,
                after: ['retired_count' => $cards->count()], staffId: (int) $actor->id,
                reasonCode: 'batch_inspection', reasonText: $reason);
            return ['retired_count' => $cards->count()];
        }, attempts: 3);
    }

    /** A scratched sample is always retired, whether its printed secret matches or not. */
    public function retire(string $suffix, Staff $actor, string $reason, ?string $sampleSecret = null): array
    {
        return DB::transaction(function () use ($suffix, $actor, $reason, $sampleSecret): array {
            $card = PreprintedCard::query()->where('suffix', $suffix)->lockForUpdate()->first();
            if (! $card || (! $actor->canManageAllStores() && (int) $card->store_id !== (int) $actor->store_id)) {
                throw new RuntimeException('卡片不存在或不属于本门店。');
            }
            if (! in_array($card->status, ['awaiting_receipt', 'stocked'], true)) {
                throw new RuntimeException('只能处理尚未出卡的预制卡。已售卡请通过销售撤销处理。');
            }
            $matches = $sampleSecret === null ? null : $this->codes->matches(
                $sampleSecret, $card->code_digest, $card->hmac_key_version, $card->suffix, false);
            $card->forceFill(['status' => 'voided', 'void_reason' => $reason])->save();
            $this->audit->record('cards.retired', 'preprinted_card', (int) $card->id,
                after: ['status' => 'voided', 'sample_matches' => $matches], staffId: (int) $actor->id,
                storeId: $card->store_id, reasonText: $reason, reasonCode: 'card_inspection');
            return ['status' => 'voided', 'sample_matches' => $matches];
        }, attempts: 3);
    }
}
