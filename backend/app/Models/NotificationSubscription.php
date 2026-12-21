<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class NotificationSubscription extends Model
{
    protected $fillable = ['redemption_order_id', 'channel', 'recipient_identifier', 'consents', 'granted_at', 'revoked_at'];

    protected function casts(): array
    {
        return [
            'recipient_identifier' => 'encrypted',
            'consents' => 'encrypted:array',
            'granted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    protected $hidden = ['recipient_identifier', 'consents'];
}
