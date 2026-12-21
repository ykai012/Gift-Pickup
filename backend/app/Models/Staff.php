<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

final class Staff extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;

    protected $table = 'staff';

    protected $fillable = [
        'store_id',
        'name',
        'username',
        'password',
        'role',
        'status',
        'last_login_at',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'password' => 'hashed',
            'last_login_at' => 'immutable_datetime',
            'permission_overrides' => 'array',
            'permission_version' => 'integer',
        ];
    }

    public function canManageAllStores(): bool
    {
        return in_array($this->role, ['admin', 'operations'], true);
    }

    public function permissions(): array
    {
        return app(\App\Services\StaffPermissionService::class)->effective($this);
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
