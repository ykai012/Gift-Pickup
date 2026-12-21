<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Sale extends Model
{
    protected $fillable = [
        'sale_no',
        'store_id',
        'staff_id',
        'status',
        'payment_method',
        'discount_cents',
        'paid_amount_cents',
        'receipt_no',
        'receipt_no_key',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'paid_amount_cents' => 'integer',
            'discount_cents' => 'integer',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function printBatches(): HasMany
    {
        return $this->hasMany(VoucherPrintBatch::class);
    }

    public function latestPrintBatch(): HasOne
    {
        return $this->hasOne(VoucherPrintBatch::class)->latestOfMany();
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(GiftVoucher::class);
    }
}
