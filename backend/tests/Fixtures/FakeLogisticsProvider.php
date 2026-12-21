<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\LogisticsProvider;

final class FakeLogisticsProvider implements LogisticsProvider
{
    public int $calls = 0;
    public array $last = [];
    public function key(): string { return 'kuaidi100'; }
    public function query(string $carrierCode, string $trackingNumber, ?string $phoneLastFour, array $credentials): array
    {
        $this->calls++;
        $this->last = [$carrierCode, $trackingNumber, $phoneLastFour];
        return ['status' => '1', 'tracks' => [['time' => '2026-12-14 12:00:00', 'status' => '运输中',
            'context' => '杨凯 13800000000 浙江省杭州市西湖区 已发出']], 'checked_at' => now()->toIso8601String()];
    }
}
