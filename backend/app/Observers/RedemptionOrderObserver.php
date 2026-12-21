<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\NotificationOutbox;
use App\Models\RedemptionOrder;

final class RedemptionOrderObserver
{
    public function updated(RedemptionOrder $order): void
    {
        if (! $order->wasChanged('status')) return;

        $event = match ($order->status) {
            'awaiting_surcharge_payment' => 'shipping_surcharge_required',
            'ready_for_pickup' => 'ready_for_pickup',
            'shipped' => 'shipment_created',
            'completed' => 'order_completed',
            'cancelled' => 'order_cancelled',
            'cancellation_pending_refund' => 'refund_processing',
            default => null,
        };
        if ($event === null) return;

        $channels = ['wechat_subscription'];
        if (\App\Models\NotificationSubscription::query()->where('redemption_order_id', $order->id)
            ->where('channel', 'sms')->whereNull('revoked_at')->exists()) $channels[] = 'sms';
        foreach ($channels as $channel) {
            NotificationOutbox::query()->firstOrCreate(
                ['redemption_order_id' => $order->id, 'event_type' => $event, 'channel' => $channel],
                ['status' => 'pending', 'attempts' => 0, 'available_at' => now()],
            );
        }
    }
}
