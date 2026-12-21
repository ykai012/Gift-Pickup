<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Refund extends Model
{
    protected $fillable = [
        'refund_no', 'payment_id', 'redemption_order_id', 'amount_cents', 'status', 'provider_refund_id', 'refunded_at', 'submitted_at',
    ];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'refunded_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime'];
    }
}
