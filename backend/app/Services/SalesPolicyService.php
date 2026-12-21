<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\IntegrationConfig;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SalesPolicyService
{
    private const KEY = 'sales_rules';

    /** @return array{receipt_required: bool} */
    public function current(): array
    {
        $settings = IntegrationConfig::query()->where('integration_key', self::KEY)->first()?->settings ?? [];
        return ['receipt_required' => (bool) ($settings['receipt_required'] ?? true)];
    }

    /** @return array{receipt_required: bool} */
    public function update(bool $receiptRequired, Staff $actor): array
    {
        if ($actor->role !== 'admin') throw new RuntimeException('Only an administrator can change sales settings.');

        return DB::transaction(function () use ($receiptRequired, $actor): array {
            $record = IntegrationConfig::query()->where('integration_key', self::KEY)->lockForUpdate()->first();
            $before = ['receipt_required' => (bool) (($record?->settings ?? [])['receipt_required'] ?? true)];
            $after = ['receipt_required' => $receiptRequired];
            if (! $record) $record = new IntegrationConfig(['integration_key' => self::KEY]);
            $record->forceFill(['settings' => $after, 'enabled' => false, 'updated_by_staff_id' => $actor->id])->save();

            app(AuditService::class)->record(
                'sales.settings.updated', 'sales_settings', 1,
                before: $before, after: $after, staffId: (int) $actor->id,
            );
            return $after;
        }, attempts: 3);
    }
}
