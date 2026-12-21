<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Store extends Model
{
    protected $fillable = [
        'code',
        'name',
        'province',
        'city',
        'district',
        'address',
        'phone',
        'opening_hours',
        'status',
    ];
}
