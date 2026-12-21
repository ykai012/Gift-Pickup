<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use Illuminate\Support\Str;

final class AuditService
{
    /**
     * Hashes state snapshots instead of persisting sensitive values such as
     * voucher secrets, addresses, or payment credentials.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function record(
        string $eventType,
        string $subjectType,
        int $subjectId,
        ?array $before = null,
        ?array $after = null,
        ?int $staffId = null,
        ?int $storeId = null,
        ?string $reasonCode = null,
        ?string $reasonText = null,
        ?string $requestId = null,
        ?string $ipAddress = null,
    ): AuditEvent {
        if ($eventType === '' || $subjectType === '' || $subjectId < 1) {
            throw new \InvalidArgumentException('Audit subject is invalid.');
        }

        return AuditEvent::query()->create([
            'staff_id' => $staffId,
            'store_id' => $storeId,
            'event_type' => $eventType,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'before_hash' => $before === null ? null : $this->hash($before),
            'after_hash' => $after === null ? null : $this->hash($after),
            'reason_code' => $reasonCode,
            'reason_text' => $reasonText,
            'request_id' => $requestId ?: (string) Str::uuid(),
            'ip_hash' => $ipAddress === null ? null : hash('sha256', $ipAddress),
        ]);
    }

    /** @param array<string, mixed> $state */
    private function hash(array $state): string
    {
        unset($state['secret_code'], $state['code_digest'], $state['pickup_code_digest']);
        return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
