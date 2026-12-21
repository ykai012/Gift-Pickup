<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VoucherPrintBatch extends Model
{
    protected $fillable = [
        'batch_no',
        'sale_id',
        'staff_id',
        'device_id',
        'idempotency_key',
        'status',
        'voucher_count',
        'printed_at',
        'failure_reason',
        'encrypted_print_payload',
        'payload_consumed_at',
        'purpose',
    ];

    protected function casts(): array
    {
        return [
            'voucher_count' => 'integer',
            'printed_at' => 'immutable_datetime',
            'payload_consumed_at' => 'immutable_datetime',
        ];
    }
}
