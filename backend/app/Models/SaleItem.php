<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SaleItem extends Model
{
    protected $fillable = [
        'sale_id',
        'product_id',
        'product_name_snapshot',
        'unit_price_cents',
        'quantity',
        'entitlement_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'unit_price_cents' => 'integer',
            'quantity' => 'integer',
            'entitlement_snapshot' => 'array',
        ];
    }
}
