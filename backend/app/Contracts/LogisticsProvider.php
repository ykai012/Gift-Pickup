<?php

declare(strict_types=1);

namespace App\Contracts;

interface LogisticsProvider
{
    public function key(): string;

    /** @param array<string, string> $credentials @return array{status: string, tracks: list<array<string, string>>, checked_at: string} */
    public function query(string $carrierCode, string $trackingNumber, ?string $phoneLastFour, array $credentials): array;
}
