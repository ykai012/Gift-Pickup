<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class NotificationOutbox extends Model
{
    protected $table = 'notification_outbox';

    protected $fillable = [
        'redemption_order_id', 'event_type', 'channel', 'status', 'attempts',
        'available_at', 'sent_at', 'provider_message_id', 'failure_code',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'processing_started_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
        ];
    }
}
