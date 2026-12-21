<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class RedemptionOrderItem extends Model
{
    protected $fillable = [
        'redemption_order_id', 'product_id', 'product_name_snapshot', 'quantity', 'unit_price_cents', 'entitlement_snapshot',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price_cents' => 'integer', 'entitlement_snapshot' => 'array'];
    }
}
