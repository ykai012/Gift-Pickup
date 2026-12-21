<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PreprintedCard extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['code_digest', 'hmac_key_version', 'prefix'];

    protected function casts(): array
    {
        return ['hmac_key_version' => 'integer', 'received_at' => 'immutable_datetime', 'assigned_at' => 'immutable_datetime'];
    }
}
