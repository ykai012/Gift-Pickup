<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PrinterDevice extends Model
{
    protected $fillable = ['device_id', 'store_id', 'secret_digest', 'status', 'last_used_at'];

    protected $hidden = ['secret_digest'];

    protected function casts(): array
    {
        return ['store_id' => 'integer', 'last_used_at' => 'immutable_datetime'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
