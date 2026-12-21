<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StaffPermissionService
{
    public const ROLES = ['admin' => '管理员', 'operations' => '运营', 'store_manager' => '店长', 'clerk' => '店员'];
    public const CATALOG = [
        'stores.view' => '查看门店', 'stores.manage' => '维护门店',
        'products.view' => '查看商品', 'products.manage' => '维护商品',
        'inventory.view' => '查看库存', 'inventory.receive' => '库存入库',
        'sales.create' => '登记销售', 'sales.reverse' => '撤销或更正销售', 'sales.discount' => '设置销售实收/折扣',
        'cards.view' => '查看预制卡库存', 'cards.receive' => '预制卡扫码入库', 'cards.manage' => '生成工厂制卡文件与抽检报废',
        'orders.view' => '查看脱敏订单', 'orders.contact' => '查看进行中订单收件资料',
        'orders.prepare' => '开始备货', 'orders.quote' => '称重计费',
        'orders.pickup' => '核销自提', 'orders.ship' => '录入运单并发货', 'orders.complete' => '确认签收',
        'reports.view' => '查看经营汇总',
        'exports.summary' => '导出经营汇总', 'exports.sales' => '导出销售记录',
        'exports.orders' => '导出订单记录', 'exports.inventory' => '导出库存',
        'exports.vouchers' => '导出凭证状态', 'exports.payments' => '导出支付记录', 'exports.refunds' => '导出退款记录',
        'printing.resolve' => '处理未知打印批次', 'printers.manage' => '管理打印设备',
        'staff.manage' => '管理员工账号', 'permissions.manage' => '管理权限矩阵与个人授权',
        'integrations.manage' => '管理服务商配置',
    ];
    private const ADMIN_ONLY = ['staff.manage', 'permissions.manage', 'integrations.manage', 'printers.manage'];
    private const HEAD_OFFICE = ['stores.manage', 'products.manage', 'printing.resolve', 'cards.manage'];
    private const SALES_MANAGEMENT = ['sales.reverse'];

    public function assignable(string $role): array
    {
        if (! isset(self::ROLES[$role])) return [];
        if ($role === 'admin') return array_keys(self::CATALOG);
        return array_values(array_diff(array_keys(self::CATALOG), self::ADMIN_ONLY,
            $role === 'operations' ? [] : self::HEAD_OFFICE,
            $role === 'clerk' ? self::SALES_MANAGEMENT : []));
    }

    public function defaults(string $role): array
    {
        if ($role === 'admin') return array_keys(self::CATALOG);
        $base = ['stores.view', 'products.view', 'inventory.view', 'sales.create', 'cards.view', 'cards.receive', 'orders.view', 'orders.contact',
            'orders.prepare', 'orders.quote', 'orders.pickup', 'orders.ship', 'orders.complete'];
        if (in_array($role, ['operations', 'store_manager'], true)) {
            $base = [...$base, 'inventory.receive', 'sales.discount', 'sales.reverse', 'reports.view',
                ...array_filter(array_keys(self::CATALOG), static fn (string $key): bool => str_starts_with($key, 'exports.'))];
        }
        if ($role === 'operations') $base = [...$base, ...self::HEAD_OFFICE];
        return array_values(array_intersect($base, $this->assignable($role)));
    }

    public function role(string $role): array
    {
        $row = DB::table('role_permissions')->where('role', $role)->first();
        return ['permissions' => $row ? json_decode($row->permissions, true, 512, JSON_THROW_ON_ERROR) : $this->defaults($role),
            'version' => $row ? (int) $row->version : 0];
    }

    public function effective(Staff $staff): array
    {
        if ($staff->role === 'admin') return array_keys(self::CATALOG);
        $permissions = $this->role((string) $staff->role)['permissions'];
        foreach (($staff->permission_overrides ?? []) as $key => $allowed) {
            $permissions = array_values(array_diff($permissions, [$key]));
            if ($allowed === true) $permissions[] = $key;
        }
        return array_values(array_unique(array_intersect($permissions, $this->assignable((string) $staff->role))));
    }

    public function matrix(): array
    {
        $roles = [];
        foreach (self::ROLES as $key => $label) {
            $roles[] = ['key' => $key, 'label' => $label, 'editable' => $key !== 'admin',
                'assignable' => $this->assignable($key), ...$this->role($key)];
        }
        return ['catalog' => self::CATALOG, 'roles' => $roles];
    }

    public function updateRole(Staff $actor, string $role, array $permissions, int $version, string $reason): array
    {
        abort_unless(isset(self::ROLES[$role]) && $role !== 'admin', 422, '管理员权限固定，不允许修改。');
        $this->validateKeys($role, $permissions);
        return DB::transaction(function () use ($actor, $role, $permissions, $version, $reason): array {
            $this->lockAdministrators($actor);
            $before = $this->role($role);
            abort_if($before['version'] !== $version, 409, '权限已被修改，请刷新后重试。');
            $permissions = array_values(array_unique($permissions));
            DB::table('role_permissions')->updateOrInsert(['role' => $role], [
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR), 'version' => $version + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            Staff::query()->where('role', $role)->orderBy('id')->lockForUpdate()->get()->each(fn (Staff $staff) => $staff->tokens()->delete());
            app(AuditService::class)->record('permissions.role.updated', 'staff_role', array_search($role, array_keys(self::ROLES), true) + 1,
                before: $before, after: ['permissions' => $permissions, 'reason' => $reason],
                staffId: (int) $actor->id, reasonCode: 'permission_change');
            return $this->matrix();
        }, attempts: 3);
    }

    public function updateStaff(Staff $actor, int $staffId, array $overrides, int $version, string $reason): Staff
    {
        return DB::transaction(function () use ($actor, $staffId, $overrides, $version, $reason): Staff {
            $this->lockAdministrators($actor);
            $staff = Staff::query()->whereKey($staffId)->lockForUpdate()->firstOrFail();
            abort_if($staff->role === 'admin' || (int) $staff->id === (int) $actor->id, 422, '管理员权限固定，不允许设置个人例外。');
            abort_if((int) $staff->permission_version !== $version, 409, '员工权限已被修改，请刷新后重试。');
            $this->validateKeys($staff->role, array_keys($overrides));
            foreach ($overrides as $value) {
                if (! is_bool($value)) throw ValidationException::withMessages(['overrides' => '个人权限值必须为布尔值。']);
            }
            $before = $staff->permission_overrides;
            $staff->forceFill(['permission_overrides' => $overrides, 'permission_version' => $version + 1])->save();
            $staff->tokens()->delete();
            app(AuditService::class)->record('permissions.staff.updated', 'staff', (int) $staff->id,
                before: ['overrides' => $before], after: ['overrides' => $overrides, 'reason' => $reason],
                staffId: (int) $actor->id, storeId: $staff->store_id, reasonCode: 'permission_change');
            return $staff;
        }, attempts: 3);
    }

    private function validateKeys(string $role, array $keys): void
    {
        if (array_diff($keys, $this->assignable($role)) !== []) {
            throw ValidationException::withMessages(['permissions' => '包含未知权限或该角色不可授予的权限。']);
        }
    }

    private function lockAdministrators(Staff $actor): void
    {
        $admins = Staff::query()->where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
        $current = $admins->firstWhere('id', $actor->id);
        abort_unless($current && $current->status === 'active', 403, '仅管理员可修改权限。');
    }
}
