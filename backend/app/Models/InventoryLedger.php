<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InventoryLedger extends Model
{
    protected $table = 'inventory_ledger';

    protected $fillable = [
        'event_key',
        'store_id',
        'product_id',
        'event_type',
        'delta_on_hand',
        'delta_reserved',
        'reference_type',
        'reference_id',
        'staff_id',
        'reason_code',
    ];
}
