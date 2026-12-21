<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotificationDeliveryUnknown;
use App\Exceptions\NotificationRejected;
use App\Models\NotificationOutbox;
use App\Models\RedemptionOrder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class NotificationDispatchService
{
    public function __construct(
        private readonly NotificationOutboxService $outbox,
        private readonly IntegrationAdapterRegistry $adapters,
        private readonly IntegrationConfigService $configs,
    ) {
    }

    /** @return array{sent: int, failed: int, skipped: int, unknown: int} */
    public function dispatch(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        if (! config('notifications.enabled', false)) throw new RuntimeException('Notifications are disabled.');
        $available = false;
        foreach (['wechat_subscription', 'sms'] as $integration) {
            $config = \App\Models\IntegrationConfig::query()->where('integration_key', $integration)->where('enabled', true)->first();
            $provider = $config?->settings['provider'] ?? '';
            if (is_string($provider) && $provider !== '' && $this->adapters->isAvailable($integration, $provider)) $available = true;
        }
        if (! $available) throw new RuntimeException(trim((string) config('notifications.driver', '')) === ''
            ? 'No notification delivery driver is configured.' : 'The configured notification driver has no reviewed adapter.');
        $this->recoverExpiredLeases();
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'unknown' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $intent = $this->claim();
            if (! $intent) break;
            if (! $this->isCurrent($intent)) {
                $this->markSkipped($intent, 'stale_intent');
                $result['skipped']++;
                continue;
            }
            try {
                $integration = $intent->channel === 'wechat_subscription' ? 'wechat_subscription' : 'sms';
                $config = \App\Models\IntegrationConfig::query()->where('integration_key', $integration)->first();
                $provider = $config?->settings['provider'] ?? ($integration === 'wechat_subscription' ? 'wechat_subscription' : '');
                if (! is_string($provider) || ! $this->adapters->isAvailable($integration, $provider)) throw new NotificationRejected('Notification adapter is unavailable.');
                $credentials = $this->configs->credentialsForAdapter($integration, $provider);
                $sent = $this->adapters->notification($provider)->send($intent, $credentials);
                $messageId = $sent['provider_message_id'] ?? null;
                if ($messageId !== null && (! is_string($messageId) || ! preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $messageId))) throw new NotificationDeliveryUnknown('Provider message ID is invalid.');
                $this->markSent($intent, $messageId);
                $result['sent']++;
            } catch (NotificationRejected) {
                $this->markFailed($intent, 'provider_rejected');
                $result['failed']++;
            } catch (\Throwable) {
                $this->markUnknown($intent);
                $result['unknown']++;
            }
        }
        return $result;
    }

    private function claim(): ?NotificationOutbox
    {
        return DB::transaction(function (): ?NotificationOutbox {
            $row = NotificationOutbox::query()
                ->whereIn('channel', ['wechat_subscription', 'sms'])->whereIn('status', ['pending', 'failed'])
                ->where('available_at', '<=', now())->where('attempts', '<', $this->outbox->maxAttempts())
                ->orderBy('available_at')->orderBy('id')->lockForUpdate()->first();
            if (! $row) return null;
            $row->forceFill([
                'status' => 'processing', 'attempts' => (int) $row->attempts + 1,
                'processing_started_at' => now(), 'lease_expires_at' => now()->addMinutes(2),
                'failure_code' => null,
            ])->save();
            return $row->fresh();
        }, attempts: 3);
    }

    private function recoverExpiredLeases(): void
    {
        NotificationOutbox::query()->where('status', 'processing')->where('lease_expires_at', '<=', now())->update([
                'status' => 'unknown', 'failure_code' => 'lease_expired',
                'processing_started_at' => null, 'lease_expires_at' => null,
            ]);
    }

    private function isCurrent(NotificationOutbox $intent): bool
    {
        $order = RedemptionOrder::query()->find($intent->redemption_order_id);
        $maxAge = max(60, min(86400, (int) config('notifications.max_age_seconds', 86400)));
        if (! $order || ! $intent->created_at || $intent->created_at->lt(now()->subSeconds($maxAge))) return false;
        return match ($intent->event_type) {
            'shipping_surcharge_required' => $order->status === 'awaiting_surcharge_payment',
            'ready_for_pickup' => $order->status === 'ready_for_pickup',
            'shipment_created' => $order->status === 'shipped',
            default => false,
        };
    }

    private function markSkipped(NotificationOutbox $intent, string $reason): void
    {
        DB::transaction(function () use ($intent, $reason): void {
            $row = NotificationOutbox::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'processing') return;
            $row->forceFill(['status' => 'skipped', 'failure_code' => $reason, 'processing_started_at' => null, 'lease_expires_at' => null])->save();
        });
    }

    private function markSent(NotificationOutbox $intent, ?string $messageId): void
    {
        DB::transaction(function () use ($intent, $messageId): void {
            $row = NotificationOutbox::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'processing') return;
            $row->forceFill(['status' => 'sent', 'sent_at' => now(), 'provider_message_id' => $messageId,
                'processing_started_at' => null, 'lease_expires_at' => null, 'failure_code' => null])->save();
        });
    }

    private function markFailed(NotificationOutbox $intent, string $reason): void
    {
        DB::transaction(function () use ($intent, $reason): void {
            $row = NotificationOutbox::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'processing') return;
            $delay = min(3600, 30 * (2 ** min(7, max(0, (int) $row->attempts - 1))));
            $row->forceFill(['status' => 'failed', 'available_at' => now()->addSeconds($delay), 'failure_code' => $reason,
                'processing_started_at' => null, 'lease_expires_at' => null])->save();
        });
    }

    private function markUnknown(NotificationOutbox $intent): void
    {
        NotificationOutbox::query()->whereKey($intent->id)->where('status', 'processing')->update([
            'status' => 'unknown', 'failure_code' => 'delivery_unknown',
            'processing_started_at' => null, 'lease_expires_at' => null,
        ]);
    }
}
