<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Product extends Model
{
    protected $fillable = [
        'sku',
        'name',
        'description',
        'price_cents',
        'validity_days',
        'supports_pickup',
        'supports_shipping',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'validity_days' => 'integer',
            'supports_pickup' => 'boolean',
            'supports_shipping' => 'boolean',
        ];
    }
}
