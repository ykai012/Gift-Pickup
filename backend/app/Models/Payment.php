<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Payment extends Model
{
    protected $fillable = [
        'payment_no', 'redemption_order_id', 'purpose', 'idempotency_key', 'amount_cents', 'status',
        'provider', 'provider_transaction_id', 'paid_at',
        'client_parameters', 'prepay_expires_at',
    ];

    protected $hidden = ['client_parameters'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer', 'paid_at' => 'immutable_datetime',
            'client_parameters' => 'encrypted:array', 'prepay_expires_at' => 'immutable_datetime',
        ];
    }
}
