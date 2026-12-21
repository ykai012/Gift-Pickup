<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Staff;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StaffManagementService
{
    public function __construct(private readonly AuditService $audit) {}

    public function create(Staff $actor, array $input): Staff
    {
        return DB::transaction(function () use ($actor, $input): Staff {
            $this->lockAdministrators($actor);
            if (in_array($input['role'], ['store_manager', 'clerk'], true)) {
                if (! Store::query()->whereKey($input['store_id'] ?? 0)->where('status', 'active')->lockForUpdate()->first()) {
                    throw ValidationException::withMessages(['store_id' => '店长和店员必须绑定有效门店。']);
                }
            } elseif (($input['store_id'] ?? null) !== null) {
                throw ValidationException::withMessages(['store_id' => '管理员和运营不绑定单一门店。']);
            }
            $staff = Staff::query()->create([...$input, 'status' => 'active']);
            $this->audit->record('staff.created', 'staff', (int) $staff->id,
                after: $staff->only(['username', 'name', 'role', 'store_id', 'status']),
                staffId: (int) $actor->id, storeId: $staff->store_id);
            return $staff;
        }, attempts: 3);
    }

    public function update(Staff $actor, int $staffId, array $input): Staff
    {
        return DB::transaction(function () use ($actor, $staffId, $input): Staff {
            $this->lockAdministrators($actor);
            $staff = Staff::query()->whereKey($staffId)->lockForUpdate()->firstOrFail();
            if ((int) $actor->id === (int) $staff->id && ($input['status'] ?? null) === 'inactive') {
                throw ValidationException::withMessages(['status' => '不能停用当前管理员自己。']);
            }
            if ((int) $actor->id === (int) $staff->id && (isset($input['role']) || array_key_exists('store_id', $input))) {
                throw ValidationException::withMessages(['role' => '不能修改当前管理员自己的角色或门店范围。']);
            }
            $newRole = $input['role'] ?? $staff->role;
            $newStoreId = array_key_exists('store_id', $input) ? $input['store_id'] : $staff->store_id;
            $scopeChanged = $newRole !== $staff->role || (int) ($newStoreId ?? 0) !== (int) ($staff->store_id ?? 0);
            $mustHaveActiveStore = in_array($newRole, ['store_manager', 'clerk'], true)
                && ($scopeChanged || ($input['status'] ?? null) === 'active');
            if ($mustHaveActiveStore) {
                if (! Store::query()->whereKey($newStoreId ?? 0)->where('status', 'active')->lockForUpdate()->first()) {
                    throw ValidationException::withMessages(['store_id' => '店长和店员必须绑定有效门店。']);
                }
            } elseif (! in_array($newRole, ['store_manager', 'clerk'], true) && $newStoreId !== null) {
                throw ValidationException::withMessages(['store_id' => '管理员和运营不绑定单一门店。']);
            }
            if ($staff->role === 'admin' && ($newRole !== 'admin' || ($input['status'] ?? null) === 'inactive')
                && Staff::query()->where('role', 'admin')->where('status', 'active')->count() <= 1) {
                throw ValidationException::withMessages(['role' => '至少需要保留一个启用的管理员账号。']);
            }
            if (($input['status'] ?? null) === 'active'
                && in_array($staff->role, ['store_manager', 'clerk'], true)
                && ! Store::query()->whereKey($staff->store_id ?? 0)->where('status', 'active')->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['status' => '请先启用员工所属门店。']);
            }
            $before = [...$staff->only(['name', 'role', 'store_id', 'status']), 'permission_overrides' => $staff->permission_overrides];
            if ($scopeChanged) {
                $staff->forceFill(['permission_overrides' => null, 'permission_version' => (int) $staff->permission_version + 1]);
            }
            $staff->fill($input)->save();
            if (isset($input['password']) || ($input['status'] ?? null) === 'inactive'
                || isset($input['role']) || array_key_exists('store_id', $input)) {
                $staff->tokens()->delete();
            }
            $this->audit->record('staff.updated', 'staff', (int) $staff->id,
                before: $before, after: [...$staff->only(['name', 'role', 'store_id', 'status']),
                    'permission_overrides' => $staff->permission_overrides, 'password_reset' => isset($input['password'])],
                staffId: (int) $actor->id, storeId: $staff->store_id);
            return $staff;
        }, attempts: 3);
    }

    private function lockAdministrators(Staff $actor): void
    {
        // Serialize administrator mutations and recheck the actor after the lock.
        // Two administrators cannot concurrently disable one another and leave none active.
        $administrators = Staff::query()->where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
        $current = $administrators->firstWhere('id', $actor->id);
        abort_unless($current && $current->status === 'active', 403, '无权管理员工。');
    }
}
