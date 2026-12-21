<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PaymentCallbackEvent extends Model
{
    protected $fillable = [
        'provider', 'event_id', 'event_type', 'payload_hash', 'processing_status', 'failure_code', 'processed_at',
    ];

    protected function casts(): array
    {
        return ['processed_at' => 'immutable_datetime'];
    }
}
