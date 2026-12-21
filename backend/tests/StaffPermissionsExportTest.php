<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Staff;
use App\Models\Store;
use App\Services\StaffManagementService;
use App\Services\StaffPermissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class StaffPermissionsExportTest extends TestCase
{
    private Application $app;
    private Store $store;
    private Store $other;
    private Staff $admin;
    private Staff $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require __DIR__ . '/../bootstrap/app.php';
        $kernel = $this->app->make(Kernel::class);
        $kernel->bootstrap();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'app.debug' => false, 'app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        $kernel->call('migrate', ['--force' => true]);
        $this->store = Store::query()->create(['code' => 'LOCAL', 'name' => '本店', 'status' => 'active']);
        $this->other = Store::query()->create(['code' => 'OTHER', 'name' => '其他店', 'status' => 'active']);
        $this->admin = $this->staff('admin');
        $this->manager = $this->staff('store_manager');
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->disconnect();
        HandleExceptions::flushState($this);
        $this->app->flush();
        parent::tearDown();
    }

    private function staff(string $role): Staff
    {
        return Staff::query()->create(['name' => $role, 'username' => $role . '-' . Staff::query()->count(),
            'password' => 'a long test password', 'role' => $role, 'status' => 'active',
            'store_id' => in_array($role, ['clerk', 'store_manager'], true) ? $this->store->id : null]);
    }

    private function http(?Staff $staff, string $path, string $method = 'GET', array $body = [], ?string $token = null): Response
    {
        $this->app->make('auth')->forgetGuards();
        $request = Request::create('https://example.test/api/staff/v1' . $path, $method, [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));
        if ($staff || $token) $request->headers->set('Authorization', 'Bearer ' . ($token ?? $staff->createToken('test')->plainTextToken));
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $response;
    }

    private function filter(array $extra = []): array
    {
        return [...['from' => now()->toDateString(), 'to' => now()->toDateString(), 'reason' => '月末数据核对'], ...$extra];
    }

    public function test_role_matrix_changes_are_audited_revoke_sessions_and_take_effect_on_routes(): void
    {
        $clerk = $this->staff('clerk');
        $oldToken = $clerk->createToken('old')->plainTextToken;
        $result = $this->http($this->admin, '/permissions/roles/clerk', 'PUT', [
            'permissions' => ['reports.view'], 'version' => 0, 'reason' => '改为仅查看汇总',
        ]);
        self::assertSame(200, $result->getStatusCode(), $result->getContent());
        self::assertSame(0, $clerk->tokens()->count());
        self::assertSame(1, DB::table('audit_events')->where('event_type', 'permissions.role.updated')->count());
        self::assertSame(401, $this->http(null, '/me', token: $oldToken)->getStatusCode());
        self::assertSame(200, $this->http($clerk, '/reports/summary?' . http_build_query($this->filter()))->getStatusCode());
        self::assertSame(403, $this->http($clerk, '/sales', 'POST')->getStatusCode());
        $me = json_decode($this->http($clerk, '/me')->getContent(), true)['data'];
        self::assertSame(['reports.view'], $me['permissions']);
        self::assertSame(409, $this->http($this->admin, '/permissions/roles/clerk', 'PUT', [
            'permissions' => [], 'version' => 0, 'reason' => '过期修改应拒绝',
        ])->getStatusCode());
        self::assertSame(1, DB::table('role_permissions')->where('role', 'clerk')->value('version'));
    }

    #[DataProvider('forbiddenGrants')]
    public function test_permission_matrix_cannot_grant_global_or_administrator_privileges(string $role, string $permission): void
    {
        self::assertSame(422, $this->http($this->admin, '/permissions/roles/' . $role, 'PUT', [
            'permissions' => [$permission], 'version' => 0, 'reason' => '尝试越权配置',
        ])->getStatusCode());
        self::assertSame(0, DB::table('role_permissions')->count());
    }

    public static function forbiddenGrants(): array
    {
        return [['admin', 'orders.view'], ['clerk', 'permissions.manage'], ['operations', 'staff.manage'],
            ['store_manager', 'stores.manage'], ['clerk', 'products.manage'], ['operations', 'unknown.permission']];
    }

    public function test_personal_allow_deny_and_inherit_override_role_defaults_and_revoke_tokens(): void
    {
        $clerk = $this->staff('clerk');
        $clerk->createToken('old');
        $response = $this->http($this->admin, '/staff/' . $clerk->id . '/permissions', 'PUT', [
            'overrides' => ['sales.create' => false, 'exports.inventory' => true], 'version' => 0, 'reason' => '临时改为库存盘点',
        ]);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(0, $clerk->tokens()->count());
        self::assertFalse($clerk->fresh()->hasPermission('sales.create'));
        self::assertTrue($clerk->fresh()->hasPermission('exports.inventory'));
        self::assertSame(403, $this->http($clerk, '/sales', 'POST')->getStatusCode());
        self::assertSame(200, $this->http($clerk, '/exports/inventory', 'POST', $this->filter())->getStatusCode());
        self::assertSame(409, $this->http($this->admin, '/staff/' . $clerk->id . '/permissions', 'PUT', [
            'overrides' => [], 'version' => 0, 'reason' => '旧版本不能覆盖',
        ])->getStatusCode());
        self::assertSame(200, $this->http($this->admin, '/staff/' . $clerk->id . '/permissions', 'PUT', [
            'overrides' => [], 'version' => 1, 'reason' => '恢复角色默认权限',
        ])->getStatusCode());
        self::assertTrue($clerk->fresh()->hasPermission('sales.create'));
        self::assertFalse($clerk->fresh()->hasPermission('exports.inventory'));
        self::assertSame(2, DB::table('audit_events')->where('event_type', 'permissions.staff.updated')->count());
    }

    public function test_personal_privilege_escalation_and_malformed_values_are_rejected(): void
    {
        $clerk = $this->staff('clerk');
        foreach ([['permissions.manage' => true], ['orders.view' => 'false'], ['invented' => true]] as $overrides) {
            self::assertSame(422, $this->http($this->admin, '/staff/' . $clerk->id . '/permissions', 'PUT', [
                'overrides' => $overrides, 'version' => 0, 'reason' => '无效授权不得写入',
            ])->getStatusCode());
        }
        self::assertSame(422, $this->http($this->admin, '/staff/' . $this->admin->id . '/permissions', 'PUT', [
            'overrides' => [], 'version' => 0, 'reason' => '不能修改管理员权限',
        ])->getStatusCode());
        self::assertNull($clerk->fresh()->permission_overrides);
    }

    public function test_role_change_clears_personal_permissions_and_bumps_version(): void
    {
        $clerk = $this->staff('clerk');
        $clerk->forceFill(['permission_overrides' => ['exports.inventory' => true], 'permission_version' => 2])->save();
        app(StaffManagementService::class)->update($this->admin, $clerk->id, ['role' => 'store_manager']);
        self::assertNull($clerk->fresh()->permission_overrides);
        self::assertSame(3, $clerk->fresh()->permission_version);
    }

    public function test_non_administrators_cannot_read_or_write_permissions(): void
    {
        $clerk = $this->staff('clerk');
        self::assertSame(401, $this->http(null, '/permissions')->getStatusCode());
        foreach ([$clerk, $this->manager, $this->staff('operations')] as $staff) {
            self::assertSame(403, $this->http($staff, '/permissions')->getStatusCode());
            self::assertSame(403, $this->http($staff, '/staff/' . $clerk->id . '/permissions', 'PUT')->getStatusCode());
            self::assertSame(403, $this->http($staff, '/permissions/roles/clerk', 'PUT')->getStatusCode());
        }
    }

    #[DataProvider('protectedRoutes')]
    public function test_every_business_action_rejects_a_role_without_permission(string $path, string $method): void
    {
        $operations = $this->staff('operations');
        app(StaffPermissionService::class)->updateRole($this->admin, 'operations', [], 0, '移除所有业务操作');
        self::assertSame(403, $this->http($operations, $path, $method)->getStatusCode());
    }

    public static function protectedRoutes(): array
    {
        return [['/stores', 'GET'], ['/stores', 'POST'], ['/stores/1', 'PATCH'], ['/products', 'GET'],
            ['/products', 'POST'], ['/products/1', 'PATCH'], ['/inventory', 'GET'], ['/inventory/receipts', 'POST'],
            ['/sales', 'POST'], ['/redemptions', 'GET'], ['/redemptions/TEST', 'GET'], ['/reports/summary', 'GET'],
            ['/redemptions/TEST/prepare', 'POST'], ['/redemptions/TEST/shipping-quote', 'POST'],
            ['/redemptions/TEST/pickup/verify', 'POST'], ['/redemptions/TEST/shipment', 'POST'],
            ['/redemptions/TEST/complete', 'POST'], ['/print-batches/TEST/resolve-unknown', 'POST']];
    }

    private function fixtures(int $storeId, string $prefix): void
    {
        $product = DB::table('products')->insertGetId(['sku' => $prefix, 'name' => '测试礼品', 'price_cents' => 10000,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inventory_balances')->insert(['store_id' => $storeId, 'product_id' => $product, 'on_hand' => 10, 'reserved' => 0]);
        $sale = DB::table('sales')->insertGetId(['sale_no' => $prefix . '-SALE', 'store_id' => $storeId, 'status' => 'paid',
            'paid_amount_cents' => 10000, 'paid_at' => now(), 'receipt_no' => '=HYPERLINK("https://example.invalid")']);
        $voucher = DB::table('gift_vouchers')->insertGetId(['public_code' => $prefix . '-VOUCHER', 'sale_id' => $sale,
            'product_id' => $product, 'code_digest' => hash('sha256', $prefix), 'entitlement_snapshot' => '{}']);
        $order = \App\Models\RedemptionOrder::query()->create(['order_no' => $prefix . '-ORDER', 'idempotency_key' => $prefix,
            'request_fingerprint' => str_repeat('a', 64), 'access_token_digest' => str_repeat('b', 64), 'voucher_id' => $voucher,
            'product_id' => $product, 'fulfillment_store_id' => $storeId, 'pickup_store_id' => $storeId, 'delivery_method' => 'pickup',
            'recipient_name' => '顾客姓名', 'recipient_phone' => '13800000000', 'shipping_address' => '不应导出的私人地址',
            'status' => 'pending_preparation']);
        $payment = DB::table('payments')->insertGetId(['payment_no' => $prefix . '-PAYMENT', 'redemption_order_id' => $order->id,
            'purpose' => 'shipping_surcharge', 'idempotency_key' => $prefix, 'amount_cents' => 500, 'provider' => 'wechat_pay',
            'status' => 'paid', 'created_at' => now()]);
        DB::table('refunds')->insert(['refund_no' => $prefix . '-REFUND', 'payment_id' => $payment,
            'redemption_order_id' => $order->id, 'amount_cents' => 500, 'status' => 'succeeded', 'created_at' => now()]);
    }

    public function test_contact_permission_is_independent_from_order_view_and_actions_remain_scoped(): void
    {
        $this->fixtures($this->store->id, 'LOCAL');
        $this->fixtures($this->other->id, 'OTHER');
        $clerk = $this->staff('clerk');
        $clerk->forceFill(['permission_overrides' => ['orders.contact' => false]])->save();
        $detail = $this->http($clerk, '/redemptions/LOCAL-ORDER');
        self::assertSame(200, $detail->getStatusCode());
        self::assertStringNotContainsString('13800000000', $detail->getContent());
        self::assertStringNotContainsString('不应导出的私人地址', $detail->getContent());
        self::assertSame(0, DB::table('audit_events')->where('event_type', 'redemption.contact.viewed')->count());
        self::assertSame(404, $this->http($clerk, '/redemptions/OTHER-ORDER/prepare', 'POST')->getStatusCode());
        self::assertSame('pending_preparation', DB::table('redemption_orders')->where('order_no', 'OTHER-ORDER')->value('status'));
        $clerk->forceFill(['permission_overrides' => null])->save();
        self::assertStringContainsString('13800000000', $this->http($clerk, '/redemptions/LOCAL-ORDER')->getContent());
        self::assertSame(1, DB::table('audit_events')->where('event_type', 'redemption.contact.viewed')->count());
    }

    public function test_discount_requires_separate_permission_and_grant_does_not_expand_store_scope(): void
    {
        $this->fixtures($this->store->id, 'LOCAL');
        $clerk = $this->staff('clerk');
        $input = ['store_id' => $this->store->id, 'payment_method' => 'cash', 'receipt_no' => 'TEST-RECEIPT-' . Str::random(8), 'paid_amount_cents' => 9000,
            'lines' => [['product_id' => DB::table('products')->value('id'), 'quantity' => 1]]];
        self::assertSame(403, $this->http($clerk, '/sales', 'POST', $input)->getStatusCode());
        $clerk->forceFill(['permission_overrides' => ['sales.discount' => true]])->save();
        self::assertSame(403, $this->http($clerk, '/sales', 'POST', [...$input, 'store_id' => $this->other->id])->getStatusCode());
        $response = $this->http($clerk, '/sales', 'POST', $input);
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
    }

    #[DataProvider('exportTypes')]
    public function test_export_datasets_are_scoped_filtered_and_audited_without_recipient_secrets(string $dataset, string $identifier): void
    {
        $this->fixtures($this->store->id, 'LOCAL');
        $this->fixtures($this->other->id, 'OTHER');
        $response = $this->http($this->manager, '/exports/' . $dataset, 'POST', $this->filter());
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $csv = $response->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        if ($identifier !== '') {
            self::assertStringContainsString('LOCAL' . $identifier, $csv);
            self::assertStringNotContainsString('OTHER' . $identifier, $csv);
        }
        foreach (['13800000000', '顾客姓名', '不应导出的私人地址', 'code_digest', str_repeat('b', 64), hash('sha256', 'LOCAL')] as $private) {
            self::assertStringNotContainsString($private, $csv);
        }
        self::assertSame(1, DB::table('audit_events')->where('event_type', 'data.exported')->count());
        $record = DB::table('data_exports')->first();
        self::assertSame($dataset, $record->dataset);
        self::assertSame($this->manager->id, (int) $record->staff_id);
        self::assertSame($this->store->id, (int) $record->store_id);
        self::assertGreaterThan(0, $record->row_count);
        self::assertSame('月末数据核对', $record->reason);
    }

    public static function exportTypes(): array
    {
        return [['summary', ''], ['sales', '-SALE'], ['orders', '-ORDER'], ['inventory', ''], ['vouchers', '-VOUCHER'], ['payments', '-PAYMENT'], ['refunds', '-REFUND']];
    }

    public function test_export_permissions_fail_closed_for_clerk_anonymous_and_disabled_store(): void
    {
        self::assertSame(401, $this->http(null, '/exports/sales', 'POST', $this->filter())->getStatusCode());
        $clerk = $this->staff('clerk');
        self::assertSame(403, $this->http($clerk, '/exports/sales', 'POST', $this->filter())->getStatusCode());
        self::assertSame(403, $this->http($clerk, '/exports')->getStatusCode());
        $this->store->update(['status' => 'inactive']);
        self::assertSame(403, $this->http($this->manager, '/exports/sales', 'POST', $this->filter())->getStatusCode());
        self::assertSame(0, DB::table('data_exports')->count());
    }

    public function test_export_rejects_cross_store_invalid_dates_missing_reason_and_unsupported_datasets(): void
    {
        foreach ([
            [$this->filter(['store_id' => $this->other->id]), 403],
            [$this->filter(['from' => '2026-01-01', 'to' => '2026-03-01']), 422],
            [$this->filter(['from' => '2026-12-02', 'to' => '2026-12-01']), 422],
            [$this->filter(['reason' => '']), 422],
        ] as [$input, $expected]) {
            self::assertSame($expected, $this->http($this->manager, '/exports/sales', 'POST', $input)->getStatusCode());
        }
        self::assertSame(404, $this->http($this->manager, '/exports/anything', 'POST', $this->filter())->getStatusCode());
        self::assertSame(0, DB::table('data_exports')->count());
    }

    public function test_export_has_inclusive_dates_hq_filter_and_csv_formula_protection(): void
    {
        $this->fixtures($this->store->id, 'LOCAL');
        $this->fixtures($this->other->id, 'OTHER');
        DB::table('sales')->where('sale_no', 'LOCAL-SALE')->update(['paid_at' => now()->startOfDay()]);
        $operations = $this->staff('operations');
        $response = $this->http($operations, '/exports/sales', 'POST', $this->filter(['store_id' => $this->store->id]));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('LOCAL-SALE', $response->getContent());
        self::assertStringNotContainsString('OTHER-SALE', $response->getContent());
        self::assertStringContainsString("'=HYPERLINK", $response->getContent());
        foreach ([" +SUM(1,2)", '-1+2', '@SUM(1)', "\t=1", "\r=1"] as $formula) {
            self::assertStringStartsWith("'", \App\Http\Controllers\Staff\ExportController::safeCell($formula));
        }
        DB::table('sales')->where('sale_no', 'LOCAL-SALE')->update(['paid_at' => now()->addDay()->startOfDay()]);
        $outside = $this->http($operations, '/exports/sales', 'POST', $this->filter(['store_id' => $this->store->id]));
        self::assertStringNotContainsString('LOCAL-SALE', $outside->getContent());
        self::assertSame(0, DB::table('data_exports')->orderByDesc('id')->value('row_count'));
    }

    public function test_export_row_limit_rejects_without_partial_download_or_audit(): void
    {
        for ($start = 0; $start < 10001; $start += 500) {
            $rows = [];
            for ($i = $start; $i < min($start + 500, 10001); $i++) $rows[] = [
                'sale_no' => 'BULK-' . $i, 'store_id' => $this->store->id, 'paid_at' => now(), 'status' => 'paid',
            ];
            DB::table('sales')->insert($rows);
        }
        $response = $this->http($this->manager, '/exports/sales', 'POST', $this->filter());
        self::assertSame(422, $response->getStatusCode());
        self::assertStringNotContainsString('BULK-', $response->getContent());
        self::assertSame(0, DB::table('data_exports')->count());
        self::assertSame(0, DB::table('audit_events')->where('event_type', 'data.exported')->count());
    }

    public function test_export_history_is_limited_to_current_permissions_and_actor_except_administrator(): void
    {
        $this->http($this->admin, '/exports/sales', 'POST', $this->filter());
        $this->http($this->manager, '/exports/inventory', 'POST', $this->filter());
        $managerHistory = json_decode($this->http($this->manager, '/exports')->getContent(), true)['data'];
        self::assertCount(1, $managerHistory);
        self::assertSame($this->manager->id, $managerHistory[0]['staff_id']);
        self::assertCount(2, json_decode($this->http($this->admin, '/exports')->getContent(), true)['data']);
        $this->manager->forceFill(['permission_overrides' => ['exports.inventory' => false]])->save();
        self::assertSame([], json_decode($this->http($this->manager, '/exports')->getContent(), true)['data']);
    }

    public function test_export_rate_limit_is_shared_across_datasets_and_does_not_double_count(): void
    {
        for ($i = 0; $i < 6; $i++) {
            self::assertSame(200, $this->http($this->manager, '/exports/' . ($i % 2 ? 'inventory' : 'sales'), 'POST', $this->filter())->getStatusCode());
        }
        self::assertSame(429, $this->http($this->manager, '/exports/summary', 'POST', $this->filter())->getStatusCode());
        self::assertSame(6, DB::table('data_exports')->count());
        self::assertSame(200, $this->http($this->admin, '/exports/sales', 'POST', $this->filter())->getStatusCode());
    }
}
