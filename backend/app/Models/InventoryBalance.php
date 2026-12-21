<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InventoryBalance extends Model
{
    protected $fillable = ['store_id', 'product_id', 'on_hand', 'reserved'];

    protected function casts(): array
    {
        return [
            'on_hand' => 'integer',
            'reserved' => 'integer',
        ];
    }
}
