<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class IntegrationConfig extends Model
{
    protected $fillable = ['integration_key', 'settings', 'enabled', 'updated_by_staff_id'];

    protected $hidden = ['settings'];

    protected function casts(): array
    {
        return [
            'settings' => 'encrypted:array',
            'enabled' => 'boolean',
            'updated_by_staff_id' => 'integer',
        ];
    }
}
