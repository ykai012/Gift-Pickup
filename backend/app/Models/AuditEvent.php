<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AuditEvent extends Model
{
    protected $fillable = [
        'staff_id',
        'store_id',
        'event_type',
        'subject_type',
        'subject_id',
        'before_hash',
        'after_hash',
        'reason_code',
        'reason_text',
        'request_id',
        'ip_hash',
    ];
}
