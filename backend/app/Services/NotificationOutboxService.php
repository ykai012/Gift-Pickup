<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NotificationOutbox;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class NotificationOutboxService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function maxAttempts(): int
    {
        return max(1, min(20, (int) config('notifications.max_attempts', 5)));
    }

    /** @return array{pending: int, failed: int, sent: int, skipped: int, unknown: int, processing: int, exhausted: int} */
    public function summary(): array
    {
        $counts = NotificationOutbox::query()
            ->select('status')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'sent' => (int) ($counts['sent'] ?? 0),
            'skipped' => (int) ($counts['skipped'] ?? 0),
            'unknown' => (int) ($counts['unknown'] ?? 0),
            'processing' => (int) ($counts['processing'] ?? 0),
            'exhausted' => (int) NotificationOutbox::query()
                ->whereIn('status', ['pending', 'failed'])
                ->where('attempts', '>=', $this->maxAttempts())
                ->count(),
        ];
    }

    /** @return list<array{id: int, event_type: string, channel: string, attempts: int, available_at: string}> */
    public function preview(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return NotificationOutbox::query()
            ->whereIn('status', ['pending', 'failed'])
            ->where('available_at', '<=', now())
            ->where('attempts', '<', $this->maxAttempts())
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'event_type', 'channel', 'attempts', 'available_at'])
            ->map(static fn (NotificationOutbox $row): array => [
                'id' => (int) $row->id,
                'event_type' => $row->event_type,
                'channel' => $row->channel,
                'attempts' => (int) $row->attempts,
                'available_at' => $row->available_at?->toIso8601String() ?? '',
            ])->all();
    }

    public function retry(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = NotificationOutbox::query()->whereKey($id)->lockForUpdate()->first();
            if (! $row) {
                throw new RuntimeException('Notification intent was not found.');
            }
            if (! in_array($row->status, ['failed', 'pending', 'unknown'], true)) {
                throw new RuntimeException('Only pending, failed or unknown notification intents can be inspected/retried.');
            }
            if ($row->status === 'unknown' && (int) $row->attempts > 0) {
                throw new RuntimeException('Unknown delivery must be checked with the provider before manual retry.');
            }
            if ((int) $row->attempts >= $this->maxAttempts()) {
                throw new RuntimeException('This notification intent has reached its retry limit.');
            }
            // Requeueing never resets the attempt count, marks delivery, or
            // copies a provider error (which might contain personal data).
            $before = ['status' => $row->status, 'attempts' => $row->attempts];
            $row->forceFill(['status' => 'pending', 'available_at' => now(), 'failure_code' => null])->save();
            $this->audit->record(
                eventType: 'notification.intent.requeued',
                subjectType: 'notification_outbox',
                subjectId: (int) $row->id,
                before: $before,
                after: ['status' => 'pending', 'attempts' => $row->attempts, 'source' => 'console'],
                reasonCode: 'manual_retry',
            );
        });
    }

    public function resolveUnknown(int $id, string $outcome): void
    {
        if (! in_array($outcome, ['retry', 'skip'], true)) throw new RuntimeException('Unknown delivery resolution is invalid.');
        DB::transaction(function () use ($id, $outcome): void {
            $row = NotificationOutbox::query()->whereKey($id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'unknown') throw new RuntimeException('Only unknown delivery intents can be resolved.');
            $before = ['status' => 'unknown', 'attempts' => $row->attempts];
            if ($outcome === 'retry') {
                if ((int) $row->attempts >= $this->maxAttempts()) throw new RuntimeException('This notification intent has reached its retry limit.');
                $row->forceFill(['status' => 'pending', 'available_at' => now(), 'failure_code' => null])->save();
            } else {
                $row->forceFill(['status' => 'skipped', 'failure_code' => 'operator_resolved'])->save();
            }
            $this->audit->record(eventType: 'notification.intent.unknown_resolved', subjectType: 'notification_outbox',
                subjectId: (int) $row->id, before: $before,
                after: ['status' => $row->status, 'attempts' => $row->attempts, 'outcome' => $outcome, 'source' => 'console'],
                reasonCode: 'provider_result_checked');
        });
    }

}
