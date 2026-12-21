<?php

declare(strict_types=1);

namespace Tests;

use App\Models\GiftVoucher;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\RedemptionOrder;
use App\Models\Store;
use App\Models\Staff;
use App\Http\Controllers\Staff\RedemptionController as StaffRedemptionController;
use App\Http\Controllers\Staff\StoreController;
use App\Services\OrderAccessTokenService;
use App\Services\RedemptionService;
use App\Services\StaffManagementService;
use App\Services\VoucherCodeService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RedemptionServiceTest extends TestCase
{
    private Application $app;
    private RedemptionService $service;
    private InventoryBalance $stock;
    private GiftVoucher $voucher;
    private string $secret;
    private const CARD_SUFFIX = '00001234';
    private const CARD_SECRET = '00123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require __DIR__ . '/../bootstrap/app.php';
        $kernel = $this->app->make(Kernel::class);
        $kernel->bootstrap();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32)),
            'security.voucher_hmac_keys' => [1 => str_repeat('v', 64)],
            'security.voucher_hmac_current_version' => 1,
            'security.order_access_hmac_key' => str_repeat('o', 64),
            'shipping.mainland_enabled' => true,
            'shipping.blocked_regions' => ['偏远'],
            'shipping.regions' => ['测试省' => ['测试市' => ['测试区', '偏远区']]],
        ]);
        $kernel->call('migrate', ['--force' => true]);
        $this->service = $this->app->make(RedemptionService::class);

        $store = Store::query()->create(['code' => 'TEST', 'name' => 'Test store', 'status' => 'active']);
        $product = Product::query()->create(['sku' => 'TEST', 'name' => 'Test gift', 'price_cents' => 10000, 'status' => 'active']);
        $this->stock = InventoryBalance::query()->create([
            'store_id' => $store->id, 'product_id' => $product->id, 'on_hand' => 1, 'reserved' => 0,
        ]);
        $codes = $this->app->make(VoucherCodeService::class);
        $this->secret = $codes->generate();
        $this->voucher = GiftVoucher::query()->create([
            'public_code' => 'ABCDEFGH2345', 'code_digest' => $codes->digest($this->secret, 1),
            'hmac_key_version' => 1, 'product_id' => $product->id, 'status' => 'active',
            'entitlement_snapshot' => ['supports_pickup' => true, 'supports_shipping' => true],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->disconnect();
        HandleExceptions::flushState($this);
        $this->app->flush();
        parent::tearDown();
    }

    private function createOrder(string $method = 'pickup'): array
    {
        return $this->service->create($this->voucher->public_code, $this->secret, [
            'recipient_name' => 'Test recipient', 'recipient_phone' => '13800000000',
            'delivery_method' => $method, 'store_id' => $method === 'pickup' ? $this->stock->store_id : null,
            'shipping_address' => $method === 'shipping' ? '{"province":"测试省","city":"测试市","district":"测试区","detail":"测试地址"}' : null,
        ], null, 'test-redemption-idempotency');
    }

    public function test_idempotent_retry_does_not_reserve_twice_and_rotates_token(): void
    {
        $first = $this->createOrder();
        $retry = $this->createOrder();
        $order = RedemptionOrder::query()->firstOrFail();
        $tokens = $this->app->make(OrderAccessTokenService::class);

        self::assertSame($first['order_no'], $retry['order_no']);
        self::assertSame(1, RedemptionOrder::query()->count());
        self::assertSame(1, $this->stock->fresh()->reserved);
        self::assertFalse($tokens->matches($order, $first['access_token']));
        self::assertTrue($tokens->matches($order, $retry['access_token']));
    }

    public function test_invalid_order_token_cannot_cancel_or_release_stock(): void
    {
        $order = $this->createOrder();
        try {
            $this->service->cancelBeforePreparation($order['order_no'], str_repeat('0', 64));
            self::fail('An invalid token must be rejected.');
        } catch (RuntimeException) {
            self::assertSame(1, $this->stock->fresh()->reserved);
            self::assertSame('locked', $this->voucher->fresh()->status);
            self::assertSame('pending_preparation', RedemptionOrder::query()->firstOrFail()->status);
        }
    }

    public function test_expired_order_access_token_cannot_read_cancel_or_issue_pickup_code(): void
    {
        $order = $this->createOrder();
        RedemptionOrder::query()->where('order_no', $order['order_no'])->update([
            'access_token_expires_at' => now()->subSecond(),
        ]);
        $stored = RedemptionOrder::query()->firstOrFail();
        $tokens = $this->app->make(OrderAccessTokenService::class);
        self::assertFalse($tokens->matches($stored, $order['access_token']));
        try {
            $this->service->cancelBeforePreparation($order['order_no'], $order['access_token']);
            self::fail('Expired access tokens must not cancel an order.');
        } catch (RuntimeException) {
            self::assertSame(1, $this->stock->fresh()->reserved);
        }
    }

    public function test_cancellation_releases_reserved_stock_and_voucher(): void
    {
        $order = $this->createOrder();
        $this->service->cancelBeforePreparation($order['order_no'], $order['access_token']);
        self::assertSame(0, $this->stock->fresh()->reserved);
        self::assertSame(1, $this->stock->fresh()->on_hand);
        self::assertSame('active', $this->voucher->fresh()->status);
        self::assertSame('cancelled', RedemptionOrder::query()->firstOrFail()->status);
    }

    public function test_cancellation_is_rejected_after_preparation(): void
    {
        $order = $this->createOrder('shipping');
        $this->service->prepare($order['order_no']);
        try {
            $this->service->cancelBeforePreparation($order['order_no'], $order['access_token']);
            self::fail('A prepared order must not be cancellable.');
        } catch (RuntimeException) {
            self::assertSame('awaiting_weight', RedemptionOrder::query()->firstOrFail()->status);
            self::assertSame(1, $this->stock->fresh()->reserved);
        }
    }

    #[DataProvider('weights')]
    public function test_shipping_rounds_each_started_extra_kilogram(int $grams, int $cents): void
    {
        $order = $this->createOrder('shipping');
        $this->service->prepare($order['order_no']);
        $quote = $this->service->quoteShipping($order['order_no'], $grams);
        self::assertSame($cents, $quote['surcharge_due_cents']);
        self::assertSame($cents > 0 ? 'awaiting_surcharge_payment' : 'ready_to_ship', $quote['status']);
    }

    public static function weights(): array
    {
        return [[1000, 0], [1001, 1000], [2000, 1000], [2001, 2000]];
    }

    public function test_pickup_code_is_only_issued_to_order_token_and_can_only_be_redeemed_once(): void
    {
        $order = $this->createOrder();
        $this->service->prepare($order['order_no']);
        try {
            $this->service->issuePickupCode($order['order_no'], str_repeat('0', 64));
            self::fail('An invalid token must not receive a pickup bearer code.');
        } catch (RuntimeException) {
            self::assertNull(RedemptionOrder::query()->firstOrFail()->pickup_code_digest);
        }

        $pickupCode = $this->service->issuePickupCode($order['order_no'], $order['access_token']);
        self::assertMatchesRegularExpression('/^\d{6}$/', $pickupCode);
        $this->service->verifyPickup($order['order_no'], $pickupCode);
        self::assertSame(0, $this->stock->fresh()->on_hand);
        self::assertSame(0, $this->stock->fresh()->reserved);
        self::assertSame('redeemed', $this->voucher->fresh()->status);
        $this->expectException(RuntimeException::class);
        $this->service->verifyPickup($order['order_no'], $pickupCode);
    }

    public function test_unpaid_surcharge_blocks_shipment_without_payment_confirmation(): void
    {
        $order = $this->createOrder('shipping');
        $this->service->prepare($order['order_no']);
        $this->service->quoteShipping($order['order_no'], 1001);
        try {
            $this->service->ship($order['order_no'], 'sf', '12345678');
            self::fail('An unpaid surcharge must block shipment.');
        } catch (RuntimeException) {
            self::assertSame('awaiting_surcharge_payment', RedemptionOrder::query()->firstOrFail()->status);
            self::assertSame(1, $this->stock->fresh()->reserved);
        }
    }

    public function test_staff_order_queue_and_detail_are_scoped_to_assigned_store(): void
    {
        $order = $this->createOrder();
        $otherStoreStaff = Staff::query()->create([
            'store_id' => 999, 'name' => 'Other store clerk', 'username' => 'other-store',
            'password' => 'a long test password', 'role' => 'clerk', 'status' => 'active',
        ]);
        $controller = $this->app->make(StaffRedemptionController::class);
        $listRequest = Request::create('/api/staff/v1/redemptions', 'GET');
        $listRequest->setUserResolver(static fn () => $otherStoreStaff);
        $listResponse = $controller->index($listRequest);
        self::assertSame([], $listResponse->getData(true)['data']['data']);

        $detailRequest = Request::create('/api/staff/v1/redemptions/' . $order['order_no'], 'GET');
        $detailRequest->setUserResolver(static fn () => $otherStoreStaff);
        $auditsBefore = \App\Models\AuditEvent::query()->count();
        try {
            $controller->show($detailRequest, $order['order_no'], $this->app->make(\App\Services\AuditService::class));
            self::fail('A store clerk must not read another store order.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            self::assertSame($auditsBefore, \App\Models\AuditEvent::query()->count());
        }

        try {
            $controller->prepare($detailRequest, $order['order_no'], $this->service);
            self::fail('A store clerk must not prepare another store order.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            self::assertSame('pending_preparation', RedemptionOrder::query()->firstOrFail()->status);
        }
    }

    public function test_queue_masks_contact_and_explicit_detail_access_is_audited_without_secrets(): void
    {
        $result = $this->createOrder();
        $clerk = new Staff(['store_id' => $this->stock->store_id, 'role' => 'clerk']);
        $clerk->id = 42;
        $request = Request::create('/api/staff/v1/redemptions', 'GET');
        $request->setUserResolver(static fn () => $clerk);
        $controller = $this->app->make(StaffRedemptionController::class);
        $row = $controller->index($request)->getData(true)['data']['data'][0];
        self::assertSame('138****0000', $row['recipient_phone']);
        self::assertSame('T**', $row['recipient_name']);
        self::assertNull($row['shipping_address']);
        $detail = $controller->show($request, $result['order_no'], $this->app->make(\App\Services\AuditService::class));
        self::assertSame('no-store, private', $detail->headers->get('Cache-Control'));
        self::assertSame('13800000000', $detail->getData(true)['data']['recipient_phone']);
        self::assertArrayNotHasKey('access_token_digest', $detail->getData(true)['data']);
        self::assertArrayNotHasKey('pickup_code_digest', $detail->getData(true)['data']);
        self::assertSame(42, (int) \App\Models\AuditEvent::query()->where('event_type', 'redemption.contact.viewed')->firstOrFail()->staff_id);
        $prepared = $controller->prepare($request, $result['order_no'], $this->service)->getData(true);
        self::assertSame(['data' => ['status' => 'ready_for_pickup']], $prepared);
        self::assertNull(RedemptionOrder::query()->firstOrFail()->pickup_code_digest);
    }

    public function test_reissuing_pickup_code_invalidates_previous_code(): void
    {
        $order = $this->createOrder();
        $this->service->prepare($order['order_no']);
        $old = $this->service->issuePickupCode($order['order_no'], $order['access_token']);
        $new = $this->service->issuePickupCode($order['order_no'], $order['access_token']);
        try {
            $this->service->verifyPickup($order['order_no'], $old);
            self::fail('An old pickup code must be rejected after replacement.');
        } catch (RuntimeException) {
            self::assertSame(1, $this->stock->fresh()->on_hand);
        }
        $this->service->verifyPickup($order['order_no'], $new);
        self::assertSame(0, $this->stock->fresh()->on_hand);
    }

    public function test_admin_staff_management_enforces_store_scope_and_revokes_sessions(): void
    {
        $admin = Staff::query()->create([
            'name' => 'System admin', 'username' => 'system-admin', 'password' => 'initial test password',
            'role' => 'admin', 'status' => 'active',
        ]);
        $management = $this->app->make(StaffManagementService::class);
        $employee = $management->create($admin, [
            'name' => 'Test clerk', 'username' => 'test-clerk', 'password' => 'a safe test password',
            'role' => 'clerk', 'store_id' => $this->stock->store_id,
        ]);
        self::assertSame((int) $this->stock->store_id, (int) $employee->store_id);
        self::assertTrue(\Illuminate\Support\Facades\Hash::check('a safe test password', $employee->password));
        $employee->createToken('test-device');
        self::assertSame(1, $employee->tokens()->count());
        $management->update($admin, (int) $employee->id, ['status' => 'inactive']);
        self::assertSame(0, $employee->tokens()->count());
        self::assertSame('inactive', $employee->fresh()->status);
    }

    public function test_last_active_admin_cannot_be_disabled(): void
    {
        $admin = Staff::query()->create([
            'name' => 'Only admin', 'username' => 'only-admin', 'password' => 'initial test password',
            'role' => 'admin', 'status' => 'active',
        ]);
        try {
            $this->app->make(StaffManagementService::class)->update($admin, (int) $admin->id, ['status' => 'inactive']);
            self::fail('The only active administrator must remain enabled.');
        } catch (\Illuminate\Validation\ValidationException) {
            self::assertSame('active', $admin->fresh()->status);
        }
    }

    public function test_store_with_pending_fulfillment_cannot_be_deactivated(): void
    {
        $this->createOrder();
        $admin = new Staff(['role' => 'admin']);
        $admin->id = 5;
        $request = Request::create('/api/staff/v1/stores/' . $this->stock->store_id, 'PATCH');
        $request->merge([
            'name' => 'Test store', 'province' => null, 'city' => null, 'district' => null,
            'address' => null, 'phone' => null, 'opening_hours' => null, 'status' => 'inactive',
        ]);
        $request->setUserResolver(static fn () => $admin);
        $controller = $this->app->make(StoreController::class);
        try {
            $controller->update($request, (int) $this->stock->store_id, $this->app->make(\App\Services\AuditService::class));
            self::fail('A store with an open order must remain active.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            self::assertSame('active', Store::query()->findOrFail($this->stock->store_id)->status);
        }
    }

    public function test_print_secrets_are_single_use_and_device_bound_and_not_stored(): void
    {
        $sale = $this->printableSale();
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $job = $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'print-request-test-001', self::CARD_SUFFIX);
        $voucher = GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail();
        self::assertSame('printing', $voucher->status);
        self::assertTrue($voucher->matchesSecret($this->app->make(VoucherCodeService::class), self::CARD_SECRET));
        self::assertSame(['card_prefix'], array_keys($job['vouchers'][0]));
        self::assertMatchesRegularExpression('/^\d{8}$/', $job['vouchers'][0]['card_prefix']);
        self::assertMatchesRegularExpression('/^\d{16}$/', $voucher->public_code);
        self::assertStringNotContainsString(self::CARD_SECRET, json_encode($voucher->getAttributes()));
        self::assertStringNotContainsString(self::CARD_SECRET, json_encode(\App\Models\VoucherPrintBatch::query()->firstOrFail()->getAttributes()));
        self::assertStringNotContainsString(self::CARD_SECRET, json_encode(\App\Models\AuditEvent::query()->get()->toArray()));
        try {
            $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'print-request-test-001', self::CARD_SUFFIX);
            self::fail('A consumed request must never replay secrets.');
        } catch (RuntimeException) {
            self::assertSame(1, \App\Models\VoucherPrintBatch::query()->count());
        }
        \App\Models\PrinterDevice::query()->create([
            'device_id' => 'other-printer', 'store_id' => $sale->store_id,
            'secret_digest' => hash('sha256', str_repeat('b', 64)), 'status' => 'active',
        ]);
        try {
            $issuance->markPrinted($job['batch_no'], 'other-printer');
            self::fail('Another device must not activate these vouchers.');
        } catch (RuntimeException) {
            self::assertSame('printing', $voucher->fresh()->status);
        }
        $issuance->markPrinted($job['batch_no'], 'test-printer');
        $issuance->markPrinted($job['batch_no'], 'test-printer');
        self::assertSame('active', $voucher->fresh()->status);
        self::assertSame(1, \App\Models\AuditEvent::query()->where('event_type', 'voucher.print.confirmed')->count());
    }

    public function test_failed_or_unknown_print_keeps_original_prefix_and_secret_for_retry(): void
    {
        $sale = $this->printableSale();
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $old = $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'print-request-test-002', self::CARD_SUFFIX);
        $issuance->markFailedOrUnknown($old['batch_no'], 'test-printer', 'unknown', 'response_lost');
        $issuance->markFailedOrUnknown($old['batch_no'], 'test-printer', 'unknown', 'response_lost');
        self::assertSame('printing', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
        $new = $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'print-request-test-003', self::CARD_SUFFIX);
        self::assertSame($old['vouchers'], $new['vouchers']);
        self::assertSame(1, GiftVoucher::query()->where('sale_id', $sale->id)->count());
        $this->expectException(RuntimeException::class);
        $issuance->markPrinted($old['batch_no'], 'test-printer');
    }

    public function test_browser_print_requires_operator_confirmation_and_voids_codes_on_unknown_result(): void
    {
        $sale = $this->printableSale();
        $actor = Staff::query()->create([
            'name' => 'Browser operator', 'username' => 'browser-operator', 'password' => 'initial test password',
            'role' => 'store_manager', 'store_id' => $sale->store_id, 'status' => 'active',
        ]);
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $job = $issuance->prepareBridgePrint((int) $sale->id, $actor, 'browser-print-request-001', self::CARD_SUFFIX);
        $voucher = GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail();
        $batch = \App\Models\VoucherPrintBatch::query()->where('batch_no', $job['batch_no'])->firstOrFail();

        self::assertSame('printing', $voucher->status);
        self::assertSame('ready', $batch->status);
        self::assertSame('bridge-' . $actor->id, $batch->device_id);
        self::assertSame(1, $job['voucher_count']);

        $issuance->markBrowserFailedOrUnknown($job['batch_no'], $actor, 'unknown', 'response_lost');
        self::assertSame('printing', $voucher->fresh()->status);
        self::assertSame('unknown', $batch->fresh()->status);

        $second = $issuance->prepareBridgePrint((int) $sale->id, $actor, 'browser-print-request-002', self::CARD_SUFFIX);
        $secondPayload = $issuance->consumeBridgePrintPayload($second['batch_no'], $actor);
        self::assertMatchesRegularExpression('/^\d{8}$/', $secondPayload['vouchers'][0]['card_prefix']);
        self::assertArrayNotHasKey('secret_code', $secondPayload['vouchers'][0]);
        $issuance->markBrowserPrinted($second['batch_no'], $actor);
        $secondBatch = \App\Models\VoucherPrintBatch::query()->where('batch_no', $second['batch_no'])->firstOrFail();
        self::assertSame('active', GiftVoucher::query()->where('print_batch_id', $secondBatch->id)->firstOrFail()->status);
    }

    public function test_browser_print_batch_is_bound_to_operator_and_store(): void
    {
        $sale = $this->printableSale();
        $actor = Staff::query()->create([
            'name' => 'Browser operator', 'username' => 'browser-operator-scope', 'password' => 'initial test password',
            'role' => 'store_manager', 'store_id' => $sale->store_id, 'status' => 'active',
        ]);
        $otherStore = Store::query()->create(['code' => 'OTHER-PRINT', 'name' => 'Other print store', 'status' => 'active']);
        $other = Staff::query()->create([
            'name' => 'Other operator', 'username' => 'other-browser-operator', 'password' => 'initial test password',
            'role' => 'store_manager', 'store_id' => $otherStore->id, 'status' => 'active',
        ]);
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $job = $issuance->prepareBridgePrint((int) $sale->id, $actor, 'browser-print-request-003', self::CARD_SUFFIX);
        try {
            $issuance->markBrowserPrinted($job['batch_no'], $other);
            self::fail('Another operator must not activate this browser print batch.');
        } catch (RuntimeException) {
            self::assertSame('printing', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
        }
        try {
            $issuance->consumeBridgePrintPayload($job['batch_no'], $other);
            self::fail('Another operator must not retrieve the bridge payload.');
        } catch (RuntimeException) {
            self::assertNotNull(\App\Models\VoucherPrintBatch::query()->where('batch_no', $job['batch_no'])->value('encrypted_print_payload'));
        }
        $issuance->consumeBridgePrintPayload($job['batch_no'], $actor);
        $issuance->markBrowserPrinted($job['batch_no'], $actor);
    }

    public function test_print_bridge_ticket_hides_code_payload_and_allows_only_one_decryption(): void
    {
        $sale = $this->printableSale();
        $actor = Staff::query()->create([
            'name' => 'Bridge operator', 'username' => 'bridge-operator-test', 'password' => 'initial test password',
            'role' => 'store_manager', 'store_id' => $sale->store_id, 'status' => 'active',
        ]);
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $ticket = $issuance->prepareBridgePrint((int) $sale->id, $actor, 'bridge-print-request-0001', self::CARD_SUFFIX);
        self::assertArrayNotHasKey('vouchers', $ticket);
        $batch = \App\Models\VoucherPrintBatch::query()->where('batch_no', $ticket['batch_no'])->firstOrFail();
        self::assertNotNull($batch->encrypted_print_payload);
        self::assertStringNotContainsString($batch->encrypted_print_payload, json_encode(\App\Models\AuditEvent::query()->get()->toArray()));

        $payload = $issuance->consumeBridgePrintPayload($ticket['batch_no'], $actor);
        self::assertMatchesRegularExpression('/^\d{8}$/', $payload['vouchers'][0]['card_prefix']);
        self::assertSame(['card_prefix'], array_keys($payload['vouchers'][0]));
        self::assertNull($batch->fresh()->encrypted_print_payload);
        self::assertNotNull($batch->fresh()->payload_consumed_at);
        try {
            $issuance->consumeBridgePrintPayload($ticket['batch_no'], $actor);
            self::fail('The bridge payload must be consumed once only.');
        } catch (RuntimeException) {
            self::assertSame('printing', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
        }
        $issuance->markBrowserPrinted($ticket['batch_no'], $actor);
        self::assertSame('active', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
    }

    public function test_six_digit_voucher_codes_lock_across_ips_and_expire_after_thirty_minutes(): void
    {
        $attempts = $this->app->make(\App\Services\VoucherAttemptGuard::class);
        $verification = $this->app->make(\App\Services\VoucherVerificationService::class);
        $wrong = $this->secret === '000000' ? '000001' : '000000';

        for ($i = 0; $i < 5; $i++) {
            try {
                $verification->verify($this->voucher->public_code, $wrong);
                self::fail('A wrong six-character code must fail verification.');
            } catch (RuntimeException $exception) {
                self::assertNotInstanceOf(\App\Exceptions\VoucherAttemptLocked::class, $exception);
            }
        }

        self::assertSame(5, (int) \Illuminate\Support\Facades\DB::table('voucher_verification_attempts')
            ->where('voucher_id', $this->voucher->id)->value('failed_attempts'));
        try {
            $verification->verify($this->voucher->public_code, $this->secret);
            self::fail('A locked voucher must reject correct codes until the lock expires.');
        } catch (\App\Exceptions\VoucherAttemptLocked $exception) {
            self::assertGreaterThan(0, $exception->retryAfterSeconds);
        }

        \Illuminate\Support\Facades\DB::table('voucher_verification_attempts')
            ->where('voucher_id', $this->voucher->id)->update(['locked_until' => now()->subSecond()]);
        self::assertSame($this->voucher->public_code, $verification->verify($this->voucher->public_code, $this->secret)['public_code']);
        self::assertSame(0, (int) \Illuminate\Support\Facades\DB::table('voucher_verification_attempts')
            ->where('voucher_id', $this->voucher->id)->count());
    }

    public function test_direct_redemption_failures_also_count_toward_voucher_lockout(): void
    {
        $wrong = $this->secret === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->service->create($this->voucher->public_code, $wrong, [
                    'recipient_name' => 'Test recipient', 'recipient_phone' => '13800000000',
                    'delivery_method' => 'pickup', 'store_id' => $this->stock->store_id,
                ], null, 'direct-wrong-code-' . str_pad((string) $i, 16, '0', STR_PAD_LEFT));
                self::fail('A wrong code must not create a redemption.');
            } catch (RuntimeException) {
                self::assertSame(0, RedemptionOrder::query()->count());
            }
        }
        self::assertSame(5, (int) \Illuminate\Support\Facades\DB::table('voucher_verification_attempts')
            ->where('voucher_id', $this->voucher->id)->value('failed_attempts'));
        $this->expectException(\App\Exceptions\VoucherAttemptLocked::class);
        $this->service->create($this->voucher->public_code, $this->secret, [
            'recipient_name' => 'Test recipient', 'recipient_phone' => '13800000000',
            'delivery_method' => 'pickup', 'store_id' => $this->stock->store_id,
        ], null, 'direct-correct-code-0001');
    }

    public function test_expired_print_confirmation_cannot_activate_and_can_be_closed(): void
    {
        $sale = $this->printableSale();
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $job = $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'print-request-test-004', self::CARD_SUFFIX);
        \App\Models\VoucherPrintBatch::query()->where('batch_no', $job['batch_no'])->update(['created_at' => now()->subMinutes(11)]);
        try {
            $issuance->markPrinted($job['batch_no'], 'test-printer');
            self::fail('Expired confirmation must not activate a voucher.');
        } catch (RuntimeException) {
            self::assertSame('printing', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
        }
        $issuance->markFailedOrUnknown($job['batch_no'], 'test-printer', 'unknown', 'device_timeout');
        self::assertSame('printing', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
    }

    public function test_printer_middleware_rejects_staff_token_http_and_inactive_device(): void
    {
        $this->printableSale();
        config(['printing.enabled' => true]);
        $middleware = new \App\Http\Middleware\AuthenticatePrinterDevice();
        $next = static fn () => response()->json(['data' => ['ok' => true]]);
        $request = Request::create('https://example.test/api/printer/v1/jobs', 'POST');
        $request->headers->set('X-Printer-Device', 'test-printer');
        $request->headers->set('Authorization', 'Bearer '.str_repeat('a', 64));
        self::assertSame(200, $middleware->handle($request, $next)->getStatusCode());
        $request->headers->set('Authorization', 'Bearer 1|staff-sanctum-token');
        self::assertSame(401, $middleware->handle($request, $next)->getStatusCode());
        $request->headers->set('Authorization', 'Bearer '.str_repeat('a', 64));
        \App\Models\PrinterDevice::query()->update(['status' => 'inactive']);
        self::assertSame(401, $middleware->handle($request, $next)->getStatusCode());
        $http = Request::create('http://example.test/api/printer/v1/jobs', 'POST');
        self::assertSame(403, $middleware->handle($http, $next)->getStatusCode());
        config(['printing.enabled' => false]);
        self::assertSame(503, $middleware->handle($request, $next)->getStatusCode());
    }

    public function test_admin_resolution_voids_unknown_print_codes_without_needing_device_secret(): void
    {
        $sale = $this->printableSale();
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $job = $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'print-request-test-005', self::CARD_SUFFIX);
        \App\Models\PrinterDevice::query()->where('device_id', 'test-printer')->update(['status' => 'inactive']);
        $admin = Staff::query()->create([
            'name' => 'Print admin', 'username' => 'print-admin', 'password' => 'initial test password',
            'role' => 'admin', 'status' => 'active',
        ]);
        $request = Request::create('/api/staff/v1/print-batches/' . $job['batch_no'] . '/resolve-unknown', 'POST');
        $request->merge(['reason_code' => 'card_destroyed_after_inspection']);
        $request->setUserResolver(static fn () => $admin);
        $response = $this->app->make(\App\Http\Controllers\Staff\PrinterDeviceController::class)
            ->resolveBatch($request, $job['batch_no'], $issuance);
        self::assertSame(['data' => ['status' => 'unknown', 'codes_voided' => false]], $response->getData(true));
        self::assertSame('printing', GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail()->status);
        self::assertSame($admin->id, (int) \App\Models\AuditEvent::query()
            ->where('event_type', 'voucher.print.unknown_resolved')->value('staff_id'));
    }

    public function test_shipping_rejects_forged_region_and_excluded_district(): void
    {
        $policy = $this->app->make(\App\Services\ShippingRegionPolicy::class);
        foreach (['虚构区', '偏远区'] as $district) {
            try {
                $policy->assertSupported(['province' => '测试省', 'city' => '测试市', 'district' => $district, 'detail' => '测试地址']);
                self::fail('Unsupported regions must be rejected.');
            } catch (RuntimeException) {
                self::assertSame(0, RedemptionOrder::query()->count());
            }
        }
        config(['shipping.regions' => []]);
        $this->expectException(RuntimeException::class);
        $policy->assertSupported(['province' => '测试省', 'city' => '测试市', 'district' => '测试区', 'detail' => '测试地址']);
    }

    public function test_signed_payment_callback_is_amount_checked_idempotent_and_unlocks_shipment(): void
    {
        $orderResult = $this->createOrder('shipping');
        $this->service->prepare($orderResult['order_no']);
        $this->service->quoteShipping($orderResult['order_no'], 1001);
        $order = RedemptionOrder::query()->where('order_no', $orderResult['order_no'])->firstOrFail();
        $payment = \App\Models\Payment::query()->create([
            'payment_no' => 'PAY-TEST-0001', 'redemption_order_id' => $order->id,
            'purpose' => 'shipping_surcharge', 'idempotency_key' => 'prepay-test-000001',
            'amount_cents' => 1000, 'status' => 'pending', 'provider' => 'test',
        ]);
        config([
            'payments.enabled' => true,
            'payments.provider' => 'test',
            'payments.callback_hmac_secret' => str_repeat('p', 40),
            'payments.callback_max_age_seconds' => 300,
        ]);
        $payload = [
            'event_id' => 'event-payment-0001', 'event_type' => 'payment.succeeded',
            'payment_no' => $payment->payment_no, 'order_no' => $order->order_no,
            'provider_transaction_id' => 'transaction-0001', 'amount_cents' => 1000,
        ];
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp."\n".$raw, str_repeat('p', 40));
        $callbacks = $this->app->make(\App\Services\PaymentCallbackService::class);
        self::assertTrue($callbacks->verifySignature($raw, $timestamp, $signature));
        $this->app->instance('env', 'production');
        self::assertFalse($callbacks->verifySignature($raw, $timestamp, $signature));
        $this->app->instance('env', 'testing');
        self::assertFalse($callbacks->verifySignature($raw, (string) (time() - 600), $signature));
        self::assertTrue($callbacks->process('test', $payload, $raw));
        self::assertFalse($callbacks->process('test', $payload, $raw));
        self::assertSame('paid', $payment->fresh()->status);
        self::assertSame('ready_to_ship', $order->fresh()->status);
        self::assertSame(1, \App\Models\PaymentCallbackEvent::query()->count());
        self::assertSame(1000, (int) $order->fresh()->surcharge_paid_cents);
    }

    public function test_payment_callback_rejects_wrong_amount_and_event_id_payload_replay(): void
    {
        $orderResult = $this->createOrder('shipping');
        $this->service->prepare($orderResult['order_no']);
        $this->service->quoteShipping($orderResult['order_no'], 1001);
        $order = RedemptionOrder::query()->where('order_no', $orderResult['order_no'])->firstOrFail();
        $payment = \App\Models\Payment::query()->create([
            'payment_no' => 'PAY-TEST-0002', 'redemption_order_id' => $order->id,
            'purpose' => 'shipping_surcharge', 'idempotency_key' => 'prepay-test-000002',
            'amount_cents' => 1000, 'status' => 'pending', 'provider' => 'test',
        ]);
        $callbacks = $this->app->make(\App\Services\PaymentCallbackService::class);
        $wrongAmount = [
            'event_id' => 'event-payment-0002', 'event_type' => 'payment.succeeded',
            'payment_no' => $payment->payment_no, 'order_no' => $order->order_no,
            'provider_transaction_id' => 'transaction-0002', 'amount_cents' => 999,
        ];
        try {
            $callbacks->process('test', $wrongAmount, json_encode($wrongAmount, JSON_THROW_ON_ERROR));
            self::fail('Mismatched payment amount must be rejected.');
        } catch (RuntimeException) {
            self::assertSame('pending', $payment->fresh()->status);
            self::assertSame(0, \App\Models\PaymentCallbackEvent::query()->count());
        }
        $valid = [...$wrongAmount, 'amount_cents' => 1000];
        $callbacks->process('test', $valid, json_encode($valid, JSON_THROW_ON_ERROR));
        $replayed = [...$valid, 'amount_cents' => 999];
        try {
            $callbacks->process('test', $replayed, json_encode($replayed, JSON_THROW_ON_ERROR));
            self::fail('A reused event ID with changed payload must be rejected.');
        } catch (RuntimeException) {
            self::assertSame(1, \App\Models\PaymentCallbackEvent::query()->count());
            self::assertSame('ready_to_ship', $order->fresh()->status);
        }
    }

    public function test_prepay_endpoint_never_claims_success_when_provider_is_disabled(): void
    {
        $orderResult = $this->createOrder('shipping');
        $this->service->prepare($orderResult['order_no']);
        $this->service->quoteShipping($orderResult['order_no'], 1001);
        $request = Request::create('/api/public/v1/redemptions/'.$orderResult['order_no'].'/payment/prepay', 'POST', [
            'provider' => 'wechat_pay',
            'idempotency_key' => 'prepay-endpoint-000001',
        ]);
        $request->headers->set('Authorization', 'Bearer '.$orderResult['access_token']);
        $response = $this->app->make(\App\Http\Controllers\Recipient\PaymentController::class)
            ->prepay(
                $request,
                $orderResult['order_no'],
                $this->app->make(OrderAccessTokenService::class),
                $this->app->make(\App\Services\PaymentService::class),
            );
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(0, \App\Models\Payment::query()->count());
        self::assertSame('awaiting_surcharge_payment', RedemptionOrder::query()->firstOrFail()->status);
    }

    private function paymentFixture(): array
    {
        $result = $this->createOrder('shipping');
        $this->service->prepare($result['order_no']);
        $this->service->quoteShipping($result['order_no'], 1001);
        $adapter = new \Tests\Fixtures\FakePaymentProvider();
        $registry = new \App\Services\IntegrationAdapterRegistry(['wechat_pay' => $adapter]);
        $this->app->instance(\App\Services\IntegrationAdapterRegistry::class, $registry);
        \App\Models\IntegrationConfig::query()->create(['integration_key' => 'wechat_pay', 'enabled' => true,
            'settings' => ['provider' => 'wechat_pay', 'api_v3_key' => str_repeat('k', 32)]]);
        config(['payments.enabled' => true]);
        return [RedemptionOrder::query()->firstOrFail(), $adapter, $this->app->make(\App\Services\PaymentService::class)];
    }

    public function test_prepay_replay_is_encrypted_and_changed_request_key_cannot_double_charge(): void
    {
        [$order, $adapter, $payments] = $this->paymentFixture();
        $first = $payments->createSurchargePrepay($order, 'wechat_pay', 'prepay-request-000001');
        $second = $payments->createSurchargePrepay($order, 'wechat_pay', 'prepay-request-000001');
        self::assertSame($first, $second);
        self::assertSame(1, $adapter->prepayCalls);
        $payment = \App\Models\Payment::query()->firstOrFail();
        self::assertStringNotContainsString('weixin://wxpay', $payment->getRawOriginal('client_parameters'));
        self::assertArrayNotHasKey('client_parameters', $payment->toArray());
        try {
            $payments->createSurchargePrepay($order, 'wechat_pay', 'prepay-request-000002');
            self::fail('Changed request keys must not create a second payment.');
        } catch (RuntimeException) {
            self::assertSame(1, \App\Models\Payment::query()->count());
            self::assertSame(1, $adapter->prepayCalls);
        }
    }

    public function test_lost_prepay_response_keeps_durable_pending_payment_and_never_retries_provider(): void
    {
        [$order, $adapter, $payments] = $this->paymentFixture();
        $adapter->timeout = true;
        foreach (['prepay-timeout-00001', 'prepay-timeout-00001', 'prepay-timeout-00002'] as $key) {
            try {
                $payments->createSurchargePrepay($order, 'wechat_pay', $key);
                self::fail('Unknown payment results must block new charges.');
            } catch (RuntimeException $error) {
                self::assertStringNotContainsString('secret-provider-payload', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
        self::assertSame(1, $adapter->prepayCalls);
        self::assertSame(1, \App\Models\Payment::query()->count());
        self::assertSame('pending', \App\Models\Payment::query()->firstOrFail()->status);
    }

    public function test_payment_master_switch_blocks_registered_adapter_before_payment_creation(): void
    {
        [$order, $adapter, $payments] = $this->paymentFixture();
        config(['payments.enabled' => false]);
        try {
            $payments->createSurchargePrepay($order, 'wechat_pay', 'prepay-disabled-00001');
            self::fail('Master switch must block dispatch.');
        } catch (\App\Exceptions\PaymentUnavailable) {
            self::assertSame(0, $adapter->prepayCalls);
            self::assertSame(0, \App\Models\Payment::query()->count());
        }
    }

    public function test_native_callback_resolves_order_after_verification_and_rejects_changed_amount_even_after_paid(): void
    {
        [$order, $adapter, $payments] = $this->paymentFixture();
        $prepay = $payments->createSurchargePrepay($order, 'wechat_pay', 'native-callback-00001');
        $adapter->callback = ['event_id' => 'native-event-00001', 'event_type' => 'payment.succeeded',
            'payment_no' => $prepay['payment_no'], 'provider_transaction_id' => 'native-txn-00001', 'amount_cents' => 1000];
        $callbacks = $this->app->make(\App\Services\ProviderPaymentCallbackService::class);
        self::assertTrue($callbacks->process('wechat_pay', 'signed-test-body-00001', []));
        self::assertFalse($callbacks->process('wechat_pay', 'signed-test-body-00001', []));
        self::assertSame('ready_to_ship', $order->fresh()->status);
        $adapter->callback['event_id'] = 'native-event-00002';
        $adapter->callback['amount_cents'] = 999;
        try {
            $callbacks->process('wechat_pay', 'signed-test-body-00002', []);
            self::fail('Paid replay must still match amount.');
        } catch (RuntimeException) {
            self::assertSame(1, \App\Models\PaymentCallbackEvent::query()->count());
            self::assertSame(1000, $order->fresh()->surcharge_paid_cents);
        }
    }

    public function test_reconciliation_requires_verified_closure_before_allowing_another_payment(): void
    {
        [$order, $adapter, $payments] = $this->paymentFixture();
        $prepay = $payments->createSurchargePrepay($order, 'wechat_pay', 'query-payment-00001');
        $operations = $this->app->make(\App\Services\PaymentReconciliationService::class);
        self::assertSame('pending', $operations->reconcilePayment($prepay['payment_no']));
        $adapter->paymentResult = ['status' => 'CLOSED'];
        self::assertSame('closed', $operations->reconcilePayment($prepay['payment_no']));
        self::assertNull(\App\Models\Payment::query()->firstOrFail()->client_parameters);
        $replacement = $payments->createSurchargePrepay($order, 'wechat_pay', 'query-payment-00002');
        self::assertNotSame($prepay['payment_no'], $replacement['payment_no']);
        self::assertSame(2, $adapter->prepayCalls);
    }

    public function test_verified_query_payment_and_refund_complete_cancellation_only_after_refund_success(): void
    {
        [$order, $adapter, $payments] = $this->paymentFixture();
        $prepay = $payments->createSurchargePrepay($order, 'wechat_pay', 'query-refund-pay-0001');
        $adapter->paymentResult = ['status' => 'SUCCESS', 'provider_transaction_id' => 'query-payment-txn-001'];
        $operations = $this->app->make(\App\Services\PaymentReconciliationService::class);
        self::assertSame('paid', $operations->reconcilePayment($prepay['payment_no']));
        $order->forceFill(['status' => 'cancellation_pending_refund'])->save();
        $payment = \App\Models\Payment::query()->firstOrFail();
        $refund = \App\Models\Refund::query()->create([
            'refund_no' => 'RFD-QUERY-000001', 'payment_id' => $payment->id,
            'redemption_order_id' => $order->id, 'amount_cents' => 1000, 'status' => 'pending',
        ]);
        self::assertSame('pending', $operations->submitRefund($refund->refund_no));
        self::assertNotNull($refund->fresh()->submitted_at);
        self::assertSame('cancellation_pending_refund', $order->fresh()->status);
        try {
            $operations->submitRefund($refund->refund_no);
            self::fail('A claimed refund must not be submitted again.');
        } catch (RuntimeException) {
            self::assertSame(1, $adapter->refundCalls);
        }
        $adapter->refundResult['status'] = 'SUCCESS';
        self::assertSame('succeeded', $operations->reconcileRefund($refund->refund_no));
        self::assertSame('cancelled', $order->fresh()->status);
        self::assertSame('succeeded', $operations->reconcileRefund($refund->refund_no));
        self::assertSame(1, $adapter->refundCalls);
    }

    public function test_alipay_prepay_request_is_signed_and_response_signature_is_mandatory(): void
    {
        $keyOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        if (PHP_OS_FAMILY === 'Windows') $keyOptions['config'] = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $key = openssl_pkey_new($keyOptions);
        openssl_pkey_export($key, $private, null, $keyOptions);
        $public = openssl_pkey_get_details($key)['key'];
        $payment = new \App\Models\Payment(['payment_no' => 'PAY-HTTP-000001', 'amount_cents' => 1000]);
        $credentials = ['app_id' => 'alipay-app-test', 'gateway_url' => 'https://openapi-sandbox.dl.alipaydev.com/gateway.do',
            'merchant_private_key' => preg_replace('/-----[^-]+-----|\s+/', '', $private), 'alipay_public_key' => $public,
            'notify_url' => 'https://merchant.example.com/api/webhooks/payments/alipay'];
        $responseData = json_encode(['code' => '10000', 'out_trade_no' => $payment->payment_no,
            'qr_code' => 'https://qr.alipay.com/test-payment'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        openssl_sign($responseData, $signature, $key, OPENSSL_ALGO_SHA256);
        $raw = '{"alipay_trade_precreate_response":'.$responseData.',"sign":"'.base64_encode($signature).'"}';
        \Illuminate\Support\Facades\Http::fake(['https://openapi-sandbox.dl.alipaydev.com/gateway.do' => \Illuminate\Support\Facades\Http::response($raw)]);
        $adapter = new \App\Integrations\Payments\AlipayProvider();
        self::assertSame('https://qr.alipay.com/test-payment', $adapter->createPrepay($payment, $credentials)['client_parameters']['code_url']);
        \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($public): bool {
            $params = $request->data();
            $signature = base64_decode($params['sign'], true);
            unset($params['sign']);
            ksort($params);
            $content = implode('&', array_map(static fn ($k, $v): string => $k.'='.$v, array_keys($params), array_values($params)));
            return openssl_verify($content, $signature, $public, OPENSSL_ALGO_SHA256) === 1
                && $params['method'] === 'alipay.trade.precreate'
                && json_decode($params['biz_content'], true)['total_amount'] === '10.00';
        });
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(str_replace('test-payment', 'tampered-payment', $raw))]);
        $this->expectException(RuntimeException::class);
        $adapter->createPrepay($payment, $credentials);
    }

    private function notificationFixture(\Tests\Fixtures\FakeNotificationChannel $channel): array
    {
        config(['notifications.enabled' => true, 'notifications.driver' => 'wechat_subscription', 'notifications.max_attempts' => 5]);
        $result = $this->createOrder('pickup');
        $order = RedemptionOrder::query()->where('order_no', $result['order_no'])->firstOrFail();
        $config = \App\Models\IntegrationConfig::query()->create(['integration_key' => 'wechat_subscription', 'enabled' => true,
            'settings' => ['provider' => 'wechat_subscription', 'app_id' => 'wx-app-test', 'app_secret' => 'secret-test']]);
        $registry = new \App\Services\IntegrationAdapterRegistry([], ['wechat_subscription' => $channel]);
        $this->app->instance(\App\Services\IntegrationAdapterRegistry::class, $registry);
        $identity = $this->app->make(\App\Services\WechatSubscriptionIdentityService::class);
        // Persist an approved recipient preference without calling an external
        // identity API; the endpoint uses a separate WeChat code exchange.
        \App\Models\NotificationSubscription::query()->create([
            'redemption_order_id' => $order->id, 'channel' => 'wechat_subscription',
            'recipient_identifier' => 'openid-test-000001', 'consents' => ['template-ready-0001' => 'accept'], 'granted_at' => now(),
        ]);
        $this->service->prepare($result['order_no']);
        $intent = \App\Models\NotificationOutbox::query()->where('redemption_order_id', $order->id)
            ->where('channel', 'wechat_subscription')->firstOrFail();
        return [$order, $intent, $channel, $this->app->make(\App\Services\NotificationDispatchService::class), $config];
    }

    public function test_notification_dispatch_sends_only_current_order_state_and_acknowledges_without_message_id(): void
    {
        $channel = new \Tests\Fixtures\FakeNotificationChannel();
        [$order, $intent, $channel, $dispatcher] = $this->notificationFixture($channel);
        self::assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0, 'unknown' => 0], $dispatcher->dispatch());
        self::assertSame(1, $channel->calls);
        self::assertSame('sent', $intent->fresh()->status);
    }

    public function test_notification_dispatch_skips_stale_and_expired_intents_without_sending(): void
    {
        $channel = new \Tests\Fixtures\FakeNotificationChannel();
        [$order, $intent, $channel, $dispatcher] = $this->notificationFixture($channel);
        RedemptionOrder::query()->whereKey($order->id)->update(['status' => 'completed']);
        self::assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 1, 'unknown' => 0], $dispatcher->dispatch());
        self::assertSame(0, $channel->calls);
        self::assertSame('skipped', $intent->fresh()->status);

        $second = \App\Models\NotificationOutbox::query()->create([
            'redemption_order_id' => $order->id, 'event_type' => 'shipment_created', 'channel' => 'wechat_subscription',
            'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'created_at' => now()->subDays(2),
        ]);
        $second->forceFill(['created_at' => now()->subDays(2)])->save();
        RedemptionOrder::query()->whereKey($order->id)->update(['status' => 'shipped']);
        self::assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 1, 'unknown' => 0], $dispatcher->dispatch());
        self::assertSame(0, $channel->calls);
        self::assertSame('skipped', $second->fresh()->status);
    }

    public function test_notification_unknown_delivery_is_not_retried_but_definitive_rejection_uses_backoff(): void
    {
        $channel = new \Tests\Fixtures\FakeNotificationChannel();
        [$order, $intent, $channel, $dispatcher] = $this->notificationFixture($channel);
        $channel->failure = new \App\Exceptions\NotificationDeliveryUnknown('provider response lost');
        self::assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 0, 'unknown' => 1], $dispatcher->dispatch());
        self::assertSame('unknown', $intent->fresh()->status);
        self::assertSame(1, $channel->calls);
        self::assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 0, 'unknown' => 0], $dispatcher->dispatch());
        self::assertSame(1, $channel->calls);
        $outbox = $this->app->make(\App\Services\NotificationOutboxService::class);
        $outbox->resolveUnknown((int) $intent->id, 'retry');
        $channel->failure = null;
        self::assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0, 'unknown' => 0], $dispatcher->dispatch());
        self::assertSame(2, $channel->calls);
        self::assertSame('sent', $intent->fresh()->status);
        self::assertSame(1, \App\Models\AuditEvent::query()->where('event_type', 'notification.intent.unknown_resolved')->count());

        $retry = \App\Models\NotificationOutbox::query()->create([
            'redemption_order_id' => $order->id, 'event_type' => 'shipment_created', 'channel' => 'wechat_subscription',
            'status' => 'pending', 'attempts' => 0, 'available_at' => now(),
        ]);
        $channel->failure = new \App\Exceptions\NotificationRejected('rejected');
        RedemptionOrder::query()->whereKey($order->id)->update(['status' => 'shipped']);
        self::assertSame(['sent' => 0, 'failed' => 1, 'skipped' => 0, 'unknown' => 0], $dispatcher->dispatch());
        self::assertSame('failed', $retry->fresh()->status);
        self::assertTrue($retry->fresh()->available_at->isFuture());
    }

    public function test_sms_consent_is_encrypted_revocable_and_only_then_creates_sms_intents(): void
    {
        $result = $this->createOrder('pickup');
        $order = RedemptionOrder::query()->where('order_no', $result['order_no'])->firstOrFail();
        $identity = $this->app->make(\App\Services\WechatSubscriptionIdentityService::class);
        $identity->registerSms($order, true);
        $subscription = \App\Models\NotificationSubscription::query()->where('channel', 'sms')->firstOrFail();
        self::assertSame('13800000000', $subscription->recipient_identifier);
        self::assertStringNotContainsString('13800000000', $subscription->getRawOriginal('recipient_identifier'));
        $this->service->prepare($result['order_no']);
        self::assertSame(1, \App\Models\NotificationOutbox::query()->where('channel', 'sms')->count());
        $identity->registerSms($order, false);
        self::assertNotNull($subscription->fresh()->revoked_at);
    }

    public function test_wechat_subscription_exchange_encrypts_openid_and_persists_only_explicit_template_consents(): void
    {
        $result = $this->createOrder('pickup');
        $order = RedemptionOrder::query()->where('order_no', $result['order_no'])->firstOrFail();
        \App\Models\IntegrationConfig::query()->create(['integration_key' => 'wechat_subscription', 'enabled' => true,
            'settings' => ['provider' => 'wechat_subscription', 'app_id' => 'wx-test-app', 'app_secret' => 'server-secret']]);
        $channel = new \Tests\Fixtures\FakeNotificationChannel();
        $this->app->instance(\App\Services\IntegrationAdapterRegistry::class,
            new \App\Services\IntegrationAdapterRegistry([], ['wechat_subscription' => $channel]));
        \Illuminate\Support\Facades\Http::fake([
            'https://api.weixin.qq.com/sns/jscode2session*' => \Illuminate\Support\Facades\Http::response(['openid' => 'openid-user-000001', 'session_key' => 'must-not-store'], 200),
        ]);
        $identity = $this->app->make(\App\Services\WechatSubscriptionIdentityService::class);
        $identity->register($order, 'valid-mini-program-code-123', ['template-ready-0001' => 'accept', 'template-pay-0001' => 'reject']);
        $saved = \App\Models\NotificationSubscription::query()->where('channel', 'wechat_subscription')->firstOrFail();
        self::assertSame('openid-user-000001', $saved->recipient_identifier);
        self::assertStringNotContainsString('openid-user-000001', $saved->getRawOriginal('recipient_identifier'));
        self::assertSame(['template-ready-0001' => 'accept', 'template-pay-0001' => 'reject'], $saved->consents);
        self::assertStringNotContainsString('must-not-store', json_encode($saved->getAttributes(), JSON_THROW_ON_ERROR));
        \Illuminate\Support\Facades\Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sns/jscode2session')
            && $request['appid'] === 'wx-test-app' && $request['js_code'] === 'valid-mini-program-code-123');
    }

    public function test_verified_refund_callback_completes_refund_waiting_cancellation_once(): void
    {
        $result = $this->createOrder('shipping');
        $order = RedemptionOrder::query()->firstOrFail();
        $order->forceFill([
            'status' => 'cancellation_pending_refund',
            'surcharge_due_cents' => 1000,
            'surcharge_paid_cents' => 1000,
        ])->save();
        $payment = \App\Models\Payment::query()->create([
            'payment_no' => 'PAY-REFUND-0001', 'redemption_order_id' => $order->id,
            'purpose' => 'shipping_surcharge', 'idempotency_key' => 'refund-prepay-0001',
            'amount_cents' => 1000, 'status' => 'paid', 'provider' => 'test',
            'provider_transaction_id' => 'refund-txn-original', 'paid_at' => now(),
        ]);
        $refund = \App\Models\Refund::query()->create([
            'refund_no' => 'RFD-TEST-0001', 'payment_id' => $payment->id,
            'redemption_order_id' => $order->id, 'amount_cents' => 1000, 'status' => 'pending',
        ]);
        config([
            'payments.enabled' => true, 'payments.provider' => 'test',
            'payments.callback_hmac_secret' => str_repeat('p', 40),
        ]);
        $payload = [
            'event_id' => 'refund-event-0001', 'event_type' => 'refund.succeeded',
            'refund_no' => $refund->refund_no, 'provider_refund_id' => 'provider-refund-0001',
            'amount_cents' => 1000,
        ];
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp."\n".$raw, str_repeat('p', 40));
        $callbacks = $this->app->make(\App\Services\PaymentCallbackService::class);
        self::assertTrue($callbacks->verifySignature($raw, $timestamp, $signature));
        self::assertTrue($callbacks->process('test', $payload, $raw));
        self::assertFalse($callbacks->process('test', $payload, $raw));
        self::assertSame('succeeded', $refund->fresh()->status);
        self::assertSame('cancelled', $order->fresh()->status);
        self::assertSame('active', $this->voucher->fresh()->status);
        self::assertSame(1, \App\Models\PaymentCallbackEvent::query()->count());
    }

    public function test_refund_callback_rejects_wrong_provider_amount_and_payment_state(): void
    {
        $result = $this->createOrder('shipping');
        $order = RedemptionOrder::query()->firstOrFail();
        $payment = \App\Models\Payment::query()->create([
            'payment_no' => 'PAY-REFUND-0002', 'redemption_order_id' => $order->id,
            'purpose' => 'shipping_surcharge', 'idempotency_key' => 'refund-prepay-0002',
            'amount_cents' => 1000, 'status' => 'pending', 'provider' => 'other-provider',
        ]);
        $refund = \App\Models\Refund::query()->create([
            'refund_no' => 'RFD-TEST-0002', 'payment_id' => $payment->id,
            'redemption_order_id' => $order->id, 'amount_cents' => 1000, 'status' => 'pending',
        ]);
        $callbacks = $this->app->make(\App\Services\PaymentCallbackService::class);
        $payload = [
            'event_id' => 'refund-event-0002', 'event_type' => 'refund.succeeded',
            'refund_no' => $refund->refund_no, 'provider_refund_id' => 'provider-refund-0002',
            'amount_cents' => 999,
        ];
        try {
            $callbacks->process('test', $payload, json_encode($payload, JSON_THROW_ON_ERROR));
            self::fail('Wrong refund amount must be rejected.');
        } catch (RuntimeException) {
            self::assertSame('pending', $refund->fresh()->status);
            self::assertSame(0, \App\Models\PaymentCallbackEvent::query()->count());
        }
        $payload['amount_cents'] = 1000;
        try {
            $callbacks->process('test', $payload, json_encode($payload, JSON_THROW_ON_ERROR));
            self::fail('Refund from an unmatched/unpaid provider transaction must be rejected.');
        } catch (RuntimeException) {
            self::assertSame('pending', $refund->fresh()->status);
            self::assertSame(0, \App\Models\PaymentCallbackEvent::query()->count());
        }
    }

    public function test_integration_config_secrets_are_encrypted_masked_and_preserved_when_blank(): void
    {
        $admin = $this->reportStaff('admin');
        $configs = $this->app->make(\App\Services\IntegrationConfigService::class);
        $secret = 'wechat-private-secret-abcdef';
        $saved = $configs->update('wechat_pay', [
            'provider' => 'wechat_pay', 'enabled' => false,
            'values' => [
                'app_id' => 'wx-test-app', 'merchant_id' => 'merchant-1001',
                'api_v3_key' => $secret, 'merchant_private_key' => 'TEST_PRIVATE_KEY',
            ],
            'clear_secrets' => [],
        ], $admin);
        self::assertFalse($saved['enabled']);
        self::assertFalse($saved['available']);
        self::assertSame(['configured' => true, 'masked' => '••••cdef'], $saved['fields']['api_v3_key']);
        self::assertSame(['value' => 'wx-test-app'], $saved['fields']['app_id']);
        $record = \App\Models\IntegrationConfig::query()->where('integration_key', 'wechat_pay')->firstOrFail();
        self::assertSame($secret, $record->settings['api_v3_key']);
        self::assertStringNotContainsString($secret, $record->getRawOriginal('settings'));
        self::assertStringNotContainsString($secret, json_encode($configs->all(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($secret, json_encode(\App\Models\AuditEvent::query()->get()->toArray(), JSON_THROW_ON_ERROR));

        $updated = $configs->update('wechat_pay', [
            'provider' => 'wechat_pay', 'enabled' => false,
            'values' => ['app_id' => 'wx-test-app-2', 'api_v3_key' => ''],
            'clear_secrets' => [],
        ], $admin);
        self::assertSame('••••cdef', $updated['fields']['api_v3_key']['masked']);
        self::assertSame($secret, $record->fresh()->settings['api_v3_key']);

        $cleared = $configs->update('wechat_pay', [
            'provider' => 'wechat_pay', 'enabled' => false,
            'values' => [], 'clear_secrets' => ['api_v3_key'],
        ], $admin);
        self::assertFalse($cleared['fields']['api_v3_key']['configured']);
        self::assertArrayNotHasKey('api_v3_key', $record->fresh()->settings);
        self::assertSame(3, \App\Models\AuditEvent::query()->where('event_type', 'integration.config.updated')->count());
    }

    public function test_integration_config_rejects_enable_unknown_fields_providers_and_private_urls_without_writing(): void
    {
        $admin = $this->reportStaff('admin');
        $configs = $this->app->make(\App\Services\IntegrationConfigService::class);
        $invalid = [
            ['provider' => 'wechat_pay', 'enabled' => true, 'values' => [], 'clear_secrets' => []],
            ['provider' => 'unknown', 'enabled' => false, 'values' => [], 'clear_secrets' => []],
            ['provider' => 'wechat_pay', 'enabled' => false, 'values' => ['unknown_secret' => 'oops'], 'clear_secrets' => []],
            ['provider' => 'alipay', 'enabled' => false, 'values' => [], 'clear_secrets' => []],
            ['provider' => 'wechat_pay', 'enabled' => false, 'values' => ['merchant_private_key' => str_repeat('x', 16001)], 'clear_secrets' => []],
        ];
        foreach ($invalid as $input) {
            try {
                $configs->update('wechat_pay', $input, $admin);
                self::fail('Invalid integration config must be rejected.');
            } catch (\Illuminate\Validation\ValidationException|RuntimeException) {
                self::assertSame(0, \App\Models\IntegrationConfig::query()->count());
            }
        }
        foreach (['http://api.example.com', 'https://localhost/api', 'https://127.0.0.1/private', 'https://user:pass@example.com/api'] as $url) {
            try {
                $configs->update('logistics', [
                    'provider' => 'kuaidi100', 'enabled' => false,
                    'values' => ['endpoint' => $url], 'clear_secrets' => [],
                ], $admin);
                self::fail('Unsafe integration endpoint must be rejected.');
            } catch (\Illuminate\Validation\ValidationException) {
                self::assertSame(0, \App\Models\IntegrationConfig::query()->count());
            }
        }
        self::assertSame(0, \App\Models\AuditEvent::query()->where('event_type', 'integration.config.updated')->count());
    }

    public function test_no_real_integration_adapter_is_registered_for_selected_channels(): void
    {
        $registry = $this->app->make(\App\Services\IntegrationAdapterRegistry::class);
        foreach ([
            ['wechat_pay', 'wechat_pay'], ['alipay', 'alipay'],
            ['wechat_subscription', 'wechat_subscription'], ['sms', 'tencent_cloud'],
            ['sms', 'aliyun_sms'], ['logistics', 'kuaidi100'], ['logistics', 'custom_https'],
        ] as [$key, $provider]) {
            self::assertFalse($registry->isAvailable($key, $provider));
        }
        foreach ([
            fn () => $registry->payment('wechat_pay'),
            fn () => $registry->payment('alipay'),
            fn () => $registry->notification('sms'),
            fn () => $registry->notification('wechat_subscription'),
            fn () => $registry->logistics('kuaidi100'),
        ] as $resolve) {
            try {
                $resolve();
                self::fail('Unimplemented real adapters must fail closed.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('integrationApiRoles')]
    public function test_integration_config_api_is_admin_only(?string $role, int $expected): void
    {
        $staff = $role === null ? null : $this->reportStaff($role);
        $this->app->make('auth')->forgetGuards();
        $request = Request::create('https://example.test/api/staff/v1/integrations', 'GET');
        $request->headers->set('Accept', 'application/json');
        if ($staff) $request->headers->set('Authorization', 'Bearer '.$staff->createToken('integration-test')->plainTextToken);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame($expected, $response->getStatusCode());
        if ($expected === 200) {
            self::assertCount(5, json_decode($response->getContent(), true)['data']);
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        }
    }

    public static function integrationApiRoles(): array
    {
        return [[null, 401], ['clerk', 403], ['operations', 403], ['admin', 200]];
    }

    public function test_admin_integration_put_preserves_blank_secrets_and_allows_clear_only_requests(): void
    {
        $admin = $this->reportStaff('admin');
        $initial = ['provider' => 'wechat_pay', 'enabled' => false, 'values' => ['api_v3_key' => 'saved-secret-0001', 'app_id' => 'test-app'], 'clear_secrets' => []];
        $response = $this->integrationPut($admin, 'wechat_pay', $initial);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertStringNotContainsString('saved-secret-0001', $response->getContent());
        self::assertSame('max-age=0, no-store, private', $response->headers->get('Cache-Control'));
        $record = \App\Models\IntegrationConfig::query()->firstOrFail();
        $blank = $this->integrationPut($admin, 'wechat_pay', [
            'provider' => 'wechat_pay', 'enabled' => false, 'values' => ['api_v3_key' => '', 'app_id' => ''], 'clear_secrets' => [],
        ]);
        self::assertSame(200, $blank->getStatusCode(), $blank->getContent());
        self::assertSame('saved-secret-0001', $record->fresh()->settings['api_v3_key']);
        self::assertSame('', $record->fresh()->settings['app_id']);
        $conflict = $this->integrationPut($admin, 'wechat_pay', [
            'provider' => 'wechat_pay', 'enabled' => false, 'values' => ['api_v3_key' => 'replacement-secret'], 'clear_secrets' => ['api_v3_key'],
        ]);
        self::assertSame(422, $conflict->getStatusCode());
        self::assertSame('saved-secret-0001', $record->fresh()->settings['api_v3_key']);
        $cleared = $this->integrationPut($admin, 'wechat_pay', [
            'provider' => 'wechat_pay', 'enabled' => false, 'values' => [], 'clear_secrets' => ['api_v3_key'],
        ]);
        self::assertSame(200, $cleared->getStatusCode(), $cleared->getContent());
        self::assertArrayNotHasKey('api_v3_key', $record->fresh()->settings);
        self::assertSame(3, \App\Models\AuditEvent::query()->where('event_type', 'integration.config.updated')->count());
    }

    #[DataProvider('integrationWriteRoles')]
    public function test_integration_put_rejects_unauthorized_roles_and_disabled_admin(?string $role, string $status, int $expected): void
    {
        $actor = $role === null ? null : $this->reportStaff($role, $status);
        $response = $this->integrationPut($actor, 'sms', [
            'provider' => 'tencent_cloud', 'enabled' => false, 'values' => ['access_key_secret' => 'do-not-store-this'], 'clear_secrets' => [],
        ]);
        self::assertSame($expected, $response->getStatusCode());
        self::assertSame(0, \App\Models\IntegrationConfig::query()->count());
        self::assertSame(0, \App\Models\AuditEvent::query()->where('event_type', 'integration.config.updated')->count());
    }

    public static function integrationWriteRoles(): array
    {
        return [[null, 'active', 401], ['operations', 'active', 403], ['store_manager', 'active', 403], ['clerk', 'active', 403], ['admin', 'inactive', 403]];
    }

    public function test_short_integration_secret_is_not_exposed_even_as_a_mask(): void
    {
        $saved = $this->app->make(\App\Services\IntegrationConfigService::class)->update('logistics', [
            'provider' => 'kuaidi100', 'enabled' => false, 'values' => ['api_key' => 'abc'], 'clear_secrets' => [],
        ], $this->reportStaff('admin'));
        self::assertSame(['configured' => true, 'masked' => '••••'], $saved['fields']['api_key']);
    }

    public function test_switching_sms_provider_clears_previous_provider_secret(): void
    {
        $admin = $this->reportStaff('admin');
        $configs = $this->app->make(\App\Services\IntegrationConfigService::class);
        $configs->update('sms', [
            'provider' => 'tencent_cloud', 'enabled' => false,
            'values' => ['access_key_secret' => 'old-provider-secret'], 'clear_secrets' => [],
        ], $admin);
        $switched = $configs->update('sms', [
            'provider' => 'aliyun_sms', 'enabled' => false,
            'values' => ['access_key_secret' => ''], 'clear_secrets' => [],
        ], $admin);
        self::assertSame('aliyun_sms', $switched['provider']);
        self::assertFalse($switched['fields']['access_key_secret']['configured']);
        self::assertArrayNotHasKey('access_key_secret', \App\Models\IntegrationConfig::query()->firstOrFail()->settings);
    }

    private function integrationPut(?Staff $staff, string $key, array $input): \Symfony\Component\HttpFoundation\Response
    {
        $this->app->make('auth')->forgetGuards();
        $request = Request::create('https://example.test/api/staff/v1/integrations/'.$key, 'PUT', [], [], [], [], json_encode($input, JSON_THROW_ON_ERROR));
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Content-Type', 'application/json');
        if ($staff) $request->headers->set('Authorization', 'Bearer '.$staff->createToken('integration-put-test')->plainTextToken);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $response;
    }

    #[DataProvider('paymentWebhookResponses')]
    public function test_payment_webhook_rejects_invalid_signatures_and_oversized_bodies(string $body, string $signature, int $expected): void
    {
        config([
            'payments.enabled' => true, 'payments.provider' => 'test',
            'payments.callback_hmac_secret' => str_repeat('p', 40),
        ]);
        $request = Request::create('https://example.test/api/webhooks/payments', 'POST', [], [], [], [], $body);
        $request->headers->set('X-Payment-Timestamp', (string) time());
        $request->headers->set('X-Payment-Signature', $signature);
        $response = $this->app->make(\App\Http\Controllers\Webhook\PaymentCallbackController::class)
            ($request, $this->app->make(\App\Services\PaymentCallbackService::class));
        self::assertSame($expected, $response->getStatusCode());
    }

    public static function paymentWebhookResponses(): array
    {
        return [['{}', str_repeat('0', 64), 401], [str_repeat('x', 65537), str_repeat('0', 64), 413]];
    }

    public function test_report_aggregates_respect_dates_and_return_no_order_or_recipient_details(): void
    {
        $result = $this->createOrder();
        $sale = $this->printableSale();
        $sale->forceFill(['paid_at' => '2026-12-14 23:59:59', 'discount_cents' => 500])->save();
        $this->voucher->forceFill(['sale_id' => $sale->id])->save();
        $order = RedemptionOrder::query()->firstOrFail();
        $order->forceFill(['created_at' => '2026-12-14 00:00:00'])->save();
        foreach (['2026-12-13 23:59:59', '2026-12-15 00:00:00'] as $index => $paidAt) {
            \App\Models\Sale::query()->create([
                'sale_no' => 'EXCLUDED-'.$index, 'store_id' => $this->stock->store_id,
                'status' => 'paid', 'paid_at' => $paidAt, 'paid_amount_cents' => 99999,
            ]);
        }
        $admin = $this->reportStaff('admin');
        $response = $this->reportHttp($admin, ['from' => '2026-12-14', 'to' => '2026-12-14']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $data = json_decode($response->getContent(), true, 32, JSON_THROW_ON_ERROR)['data'];
        self::assertSame(['count' => 1, 'paid_amount_cents' => 10000, 'discount_cents' => 500], $data['sales']);
        self::assertSame(1, $data['orders']['count']);
        self::assertSame([['status' => 'pending_preparation', 'count' => 1]], $data['orders']['by_status']);
        self::assertSame([['status' => 'locked', 'count' => 1]], $data['vouchers']);
        foreach ([$result['order_no'], $this->secret, $result['access_token'], '13800000000', 'Test recipient', 'recipient_phone', 'shipping_address', 'code_digest'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $response->getContent());
        }
    }

    public function test_report_store_manager_cannot_select_another_store_and_operations_can_filter(): void
    {
        $this->createOrder();
        $this->printableSale();
        $other = Store::query()->create(['code' => 'OTHER', 'name' => 'Other store', 'status' => 'active']);
        \App\Models\Sale::query()->create([
            'sale_no' => 'OTHER-REPORT-SALE', 'store_id' => $other->id,
            'status' => 'paid', 'paid_at' => now(), 'paid_amount_cents' => 99999,
        ]);
        $query = ['from' => now()->toDateString(), 'to' => now()->toDateString(), 'store_id' => $other->id];
        $managerResponse = $this->reportHttp($this->reportStaff('store_manager'), $query);
        self::assertSame(200, $managerResponse->getStatusCode());
        $manager = json_decode($managerResponse->getContent(), true)['data'];
        self::assertSame((int) $this->stock->store_id, $manager['store_id']);
        self::assertSame(10000, $manager['sales']['paid_amount_cents']);
        self::assertSame(1, $manager['orders']['count']);
        $operationsResponse = $this->reportHttp($this->reportStaff('operations'), $query);
        self::assertSame(200, $operationsResponse->getStatusCode());
        $operations = json_decode($operationsResponse->getContent(), true)['data'];
        self::assertSame((int) $other->id, $operations['store_id']);
        self::assertSame(99999, $operations['sales']['paid_amount_cents']);
        self::assertSame(0, $operations['orders']['count']);
    }

    #[DataProvider('reportDeniedRoles')]
    public function test_report_route_rejects_unauthenticated_clerk_and_disabled_staff(?string $role, string $status, int $expected): void
    {
        $staff = $role === null ? null : $this->reportStaff($role, $status);
        $response = $this->reportHttp($staff, ['from' => '2026-12-14', 'to' => '2026-12-14']);
        self::assertSame($expected, $response->getStatusCode());
        self::assertArrayNotHasKey('data', json_decode($response->getContent(), true));
    }

    public static function reportDeniedRoles(): array
    {
        return [[null, 'active', 401], ['clerk', 'active', 403], ['admin', 'inactive', 403]];
    }

    #[DataProvider('reportDateRanges')]
    public function test_report_date_range_is_limited_to_32_inclusive_days(string $from, string $to, int $expected): void
    {
        $response = $this->reportHttp($this->reportStaff('admin'), compact('from', 'to'));
        self::assertSame($expected, $response->getStatusCode());
    }

    public static function reportDateRanges(): array
    {
        return [
            ['2026-12-01', '2027-01-01', 200],
            ['2026-12-01', '2027-01-02', 422],
            ['2026-12-14', '2026-12-13', 422],
            ['2026-02-30', '2026-03-01', 422],
        ];
    }

    public function test_notification_intent_is_deduplicated_and_contains_no_contact_or_credentials(): void
    {
        $result = $this->createOrder();
        $this->service->prepare($result['order_no']);
        $order = RedemptionOrder::query()->firstOrFail();
        // A retry or unrelated model update must not create another intent.
        $order->forceFill(['status' => 'ready_for_pickup'])->save();
        $order->forceFill(['recipient_name' => 'Changed test recipient'])->save();
        (new \App\Observers\RedemptionOrderObserver())->updated($order);
        $this->service->issuePickupCode($result['order_no'], $result['access_token']);
        self::assertSame(1, \App\Models\NotificationOutbox::query()->count());
        $intent = \App\Models\NotificationOutbox::query()->firstOrFail();
        self::assertSame('ready_for_pickup', $intent->event_type);
        self::assertSame('pending', $intent->status);
        self::assertSame(0, $intent->attempts);
        self::assertNull($intent->sent_at);
        $stored = json_encode($intent->getAttributes(), JSON_THROW_ON_ERROR);
        foreach ([$result['order_no'], $this->secret, $result['access_token'], '13800000000', 'Changed test recipient', 'recipient_phone', 'shipping_address', 'pickup_code'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $stored);
        }
    }

    public function test_notification_intent_rolls_back_with_order_transaction(): void
    {
        $result = $this->createOrder();
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($result): void {
                $this->service->prepare($result['order_no']);
                self::assertSame(1, \App\Models\NotificationOutbox::query()->count());
                throw new RuntimeException('Simulated transaction failure.');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated transaction failure.', $exception->getMessage());
        }
        self::assertSame(0, \App\Models\NotificationOutbox::query()->count());
        self::assertSame('pending_preparation', RedemptionOrder::query()->firstOrFail()->status);
        $this->service->prepare($result['order_no']);
        self::assertSame(1, \App\Models\NotificationOutbox::query()->count());
    }

    public function test_shipping_creates_expected_notification_intents(): void
    {
        $result = $this->createOrder('shipping');
        $this->service->prepare($result['order_no']);
        self::assertSame(0, \App\Models\NotificationOutbox::query()->count());
        $this->service->quoteShipping($result['order_no'], 1000);
        $this->service->ship($result['order_no'], 'sf', '12345678');
        $this->service->completeShipment($result['order_no']);
        self::assertSame(['order_completed', 'shipment_created'], \App\Models\NotificationOutbox::query()->orderBy('event_type')->pluck('event_type')->all());
    }

    #[DataProvider('notificationEvents')]
    public function test_surcharge_and_cancellation_intents_remain_pending(string $action, string $event): void
    {
        $result = $this->createOrder('shipping');
        if ($action === 'cancel') {
            $this->service->cancelBeforePreparation($result['order_no'], $result['access_token']);
        } else {
            $this->service->prepare($result['order_no']);
            $this->service->quoteShipping($result['order_no'], 1001);
        }
        self::assertSame(1, \App\Models\NotificationOutbox::query()->count());
        $intent = \App\Models\NotificationOutbox::query()->firstOrFail();
        self::assertSame($event, $intent->event_type);
        self::assertSame('pending', $intent->status);
        self::assertSame(0, $intent->attempts);
        self::assertNull($intent->sent_at);
    }

    public static function notificationEvents(): array
    {
        return [['cancel', 'order_cancelled'], ['quote', 'shipping_surcharge_required']];
    }

    public function test_outbox_preview_and_dispatch_dry_run_do_not_change_or_disclose_order_data(): void
    {
        config(['notifications.enabled' => false, 'notifications.driver' => '', 'notifications.max_attempts' => 5]);
        $result = $this->createOrder();
        $this->service->prepare($result['order_no']);
        $ready = \App\Models\NotificationOutbox::query()->firstOrFail();
        $ready->forceFill(['available_at' => now()->subMinutes(5)])->save();
        $future = \App\Models\NotificationOutbox::query()->create([
            'redemption_order_id' => $ready->redemption_order_id, 'event_type' => 'order_completed',
            'channel' => 'wechat_subscription', 'status' => 'pending', 'attempts' => 0,
            'available_at' => now()->addHour(),
        ]);
        $exhausted = \App\Models\NotificationOutbox::query()->create([
            'redemption_order_id' => $ready->redemption_order_id, 'event_type' => 'shipment_created',
            'channel' => 'wechat_subscription', 'status' => 'failed', 'attempts' => 5,
            'available_at' => now()->subMinute(),
        ]);
        $rowsBefore = \App\Models\NotificationOutbox::query()->orderBy('id')->get()->toArray();
        $auditsBefore = \App\Models\AuditEvent::query()->count();
        $kernel = $this->app->make(Kernel::class);
        self::assertSame(0, $kernel->call('notifications:outbox', ['action' => 'preview', '--limit' => 1]));
        $output = $kernel->output();
        $preview = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['pending' => 2, 'failed' => 1, 'sent' => 0, 'skipped' => 0, 'unknown' => 0, 'processing' => 0, 'exhausted' => 1], $preview['summary']);
        self::assertSame([(int) $ready->id], array_column($preview['ready'], 'id'));
        self::assertSame(0, $kernel->call('notifications:outbox', ['action' => 'dispatch', '--dry-run' => true]));
        $dryRun = $kernel->output();
        self::assertSame($preview['ready'], json_decode($dryRun, true, 32, JSON_THROW_ON_ERROR));
        foreach ([$result['order_no'], $result['access_token'], $this->secret, '13800000000', 'recipient_name', 'redemption_order_id', 'shipping_address'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $output.$dryRun);
        }
        self::assertSame($rowsBefore, \App\Models\NotificationOutbox::query()->orderBy('id')->get()->toArray());
        self::assertSame($auditsBefore, \App\Models\AuditEvent::query()->count());
        self::assertNull($ready->fresh()->sent_at);
        self::assertSame(0, $future->fresh()->attempts);
        self::assertSame(5, $exhausted->fresh()->attempts);
    }

    public function test_outbox_manual_retry_is_audited_without_resetting_attempts_or_marking_sent(): void
    {
        config(['notifications.max_attempts' => 5]);
        $result = $this->createOrder();
        $this->service->prepare($result['order_no']);
        $row = \App\Models\NotificationOutbox::query()->firstOrFail();
        $row->forceFill([
            'status' => 'failed', 'attempts' => 2, 'failure_code' => 'provider_timeout',
            'available_at' => now()->addHour(),
        ])->save();
        $kernel = $this->app->make(Kernel::class);
        self::assertSame(0, $kernel->call('notifications:outbox', ['action' => 'retry', 'id' => $row->id]));
        $row->refresh();
        self::assertSame('pending', $row->status);
        self::assertSame(2, $row->attempts);
        self::assertTrue($row->available_at->lessThanOrEqualTo(now()));
        self::assertNull($row->failure_code);
        self::assertNull($row->sent_at);
        $audit = \App\Models\AuditEvent::query()->where('event_type', 'notification.intent.requeued')->firstOrFail();
        self::assertSame((int) $row->id, (int) $audit->subject_id);
        self::assertSame('manual_retry', $audit->reason_code);
    }

    #[DataProvider('blockedOutboxRetries')]
    public function test_outbox_retry_cannot_reset_limits_or_requeue_completed_or_claimed_work(string $status, int $attempts): void
    {
        config(['notifications.max_attempts' => 5]);
        $result = $this->createOrder();
        $this->service->prepare($result['order_no']);
        $row = \App\Models\NotificationOutbox::query()->firstOrFail();
        $row->forceFill(['status' => $status, 'attempts' => $attempts, 'failure_code' => 'provider_timeout'])->save();
        $before = $row->getAttributes();
        $auditsBefore = \App\Models\AuditEvent::query()->count();
        $kernel = $this->app->make(Kernel::class);
        self::assertSame(1, $kernel->call('notifications:outbox', ['action' => 'retry', 'id' => $row->id]));
        self::assertSame($before, $row->fresh()->getAttributes());
        self::assertSame($auditsBefore, \App\Models\AuditEvent::query()->count());
    }

    public static function blockedOutboxRetries(): array
    {
        return [['failed', 5], ['pending', 5], ['sent', 1], ['processing', 1]];
    }

    #[DataProvider('unconfiguredOutboxDrivers')]
    public function test_outbox_dispatch_fails_closed_without_consuming_attempts(bool $enabled, string $driver, string $expectedMessage): void
    {
        config(['notifications.enabled' => $enabled, 'notifications.driver' => $driver]);
        $result = $this->createOrder();
        $this->service->prepare($result['order_no']);
        $row = \App\Models\NotificationOutbox::query()->firstOrFail();
        $before = $row->getAttributes();
        $kernel = $this->app->make(Kernel::class);
        self::assertSame(1, $kernel->call('notifications:outbox', ['action' => 'dispatch']));
        self::assertStringContainsString($expectedMessage, $kernel->output());
        self::assertSame($before, $row->fresh()->getAttributes());
    }

    public static function unconfiguredOutboxDrivers(): array
    {
        return [
            [false, '', 'Notifications are disabled.'],
            [true, '', 'No notification delivery driver is configured.'],
            [true, 'wechat_subscription', 'has no reviewed adapter.'],
        ];
    }

    #[DataProvider('invalidOutboxArguments')]
    public function test_outbox_invalid_arguments_including_retry_dry_run_never_mutate_data(array $arguments): void
    {
        $result = $this->createOrder();
        $this->service->prepare($result['order_no']);
        $row = \App\Models\NotificationOutbox::query()->firstOrFail();
        $before = $row->getAttributes();
        self::assertNotSame(0, $this->app->make(Kernel::class)->call('notifications:outbox', $arguments));
        self::assertSame($before, $row->fresh()->getAttributes());
        self::assertSame(0, \App\Models\AuditEvent::query()->where('event_type', 'notification.intent.requeued')->count());
    }

    public static function invalidOutboxArguments(): array
    {
        return [
            [['action' => 'retry', 'id' => '1', '--dry-run' => true]],
            [['action' => 'retry', 'id' => '1invalid']],
            [['action' => 'retry']],
            [['action' => 'retry', 'id' => '999999']],
            [['action' => 'preview', '--limit' => 'abc']],
            [['action' => 'preview', '--limit' => '201']],
            [['action' => 'preview', 'id' => '1']],
            [['action' => 'unsupported']],
        ];
    }

    public function test_completed_redemption_blocks_sale_reversal_and_list_marks_sale_non_reversible(): void
    {
        $sale = $this->printableSale();
        $issuance = $this->app->make(\App\Services\SaleVoucherIssuanceService::class);
        $job = $issuance->preparePrint((int) $sale->id, null, 'test-printer', 'reverse-guard-print-01', self::CARD_SUFFIX);
        $issuance->markPrinted($job['batch_no'], 'test-printer');
        $voucher = GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail();

        $created = $this->service->create($voucher->public_code, self::CARD_SECRET, [
            'recipient_name' => 'Test recipient', 'recipient_phone' => '13800000000',
            'delivery_method' => 'pickup', 'store_id' => $this->stock->store_id, 'shipping_address' => null,
        ], null, 'reverse-guard-redemption-01');
        $this->service->prepare($created['order_no']);
        $pickupCode = $this->service->issuePickupCode($created['order_no'], $created['access_token']);
        $this->service->verifyPickup($created['order_no'], $pickupCode);

        self::assertSame('completed', RedemptionOrder::query()->where('order_no', $created['order_no'])->value('status'));
        self::assertSame('redeemed', GiftVoucher::query()->where('sale_id', $sale->id)->value('status'));

        $admin = new Staff(['role' => 'admin']);
        $admin->id = 77;
        $manual = $this->app->make(\App\Services\ManualSaleService::class);

        try {
            $manual->reverse((int) $sale->id, $admin, '尝试回退已完成销售');
            self::fail('A redeemed gift must never be reversed.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('兑换或履约', $exception->getMessage());
        }
        self::assertSame('paid', $sale->fresh()->status);
        self::assertSame('redeemed', GiftVoucher::query()->where('sale_id', $sale->id)->value('status'));

        $request = Request::create('https://example.test/api/staff/v1/sales', 'GET');
        $request->setUserResolver(static fn () => $admin);
        $response = $this->app->make(\App\Http\Controllers\Staff\BrowserPrintController::class)->index($request, $manual);
        $rows = collect($response->getData(true)['data']['data']);
        $row = $rows->firstWhere('sale_id', (int) $sale->id);
        self::assertFalse($row['reversible']);
        self::assertNotNull($row['reverse_block_reason']);
    }

    public function test_paid_sale_without_redemption_is_marked_reversible(): void
    {
        $sale = \App\Models\Sale::query()->create([
            'sale_no' => 'SALE-REVERSIBLE-TEST', 'store_id' => $this->stock->store_id,
            'status' => 'paid', 'paid_at' => now(), 'paid_amount_cents' => 10000,
        ]);
        $admin = new Staff(['role' => 'admin']);
        $admin->id = 78;
        $manual = $this->app->make(\App\Services\ManualSaleService::class);
        $request = Request::create('https://example.test/api/staff/v1/sales', 'GET');
        $request->setUserResolver(static fn () => $admin);

        $response = $this->app->make(\App\Http\Controllers\Staff\BrowserPrintController::class)->index($request, $manual);
        $row = collect($response->getData(true)['data']['data'])->firstWhere('sale_id', (int) $sale->id);
        self::assertTrue($row['reversible']);
        self::assertNull($row['reverse_block_reason']);
    }

    private function reportStaff(string $role, string $status = 'active'): Staff
    {
        return Staff::query()->create([
            'name' => 'Report test user', 'username' => 'report-'.$role, 'password' => 'a safe test password',
            'role' => $role, 'status' => $status,
            'store_id' => in_array($role, ['store_manager', 'clerk'], true) ? $this->stock->store_id : null,
        ]);
    }

    private function reportHttp(?Staff $staff, array $query): \Symfony\Component\HttpFoundation\Response
    {
        // Each request resolves its own bearer token, including when several
        // different roles are exercised in the same test application.
        $this->app->make('auth')->forgetGuards();
        $request = Request::create('https://example.test/api/staff/v1/reports/summary?'.http_build_query($query), 'GET');
        $request->headers->set('Accept', 'application/json');
        if ($staff) $request->headers->set('Authorization', 'Bearer '.$staff->createToken('report-test')->plainTextToken);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $response;
    }

    private function printableSale(): \App\Models\Sale
    {
        \App\Models\PreprintedCard::query()->create([
            'batch_id' => 1, 'suffix' => self::CARD_SUFFIX,
            'code_digest' => $this->app->make(VoucherCodeService::class)->digest(self::CARD_SECRET, 1, self::CARD_SUFFIX),
            'hmac_key_version' => 1, 'status' => 'stocked', 'store_id' => $this->stock->store_id, 'received_at' => now(),
        ]);
        \App\Models\PrinterDevice::query()->create([
            'device_id' => 'test-printer', 'store_id' => $this->stock->store_id,
            'secret_digest' => hash('sha256', str_repeat('a', 64)), 'status' => 'active',
        ]);
        $sale = \App\Models\Sale::query()->create([
            'sale_no' => 'SALE-PRINT-TEST', 'store_id' => $this->stock->store_id,
            'status' => 'paid', 'paid_at' => now(), 'paid_amount_cents' => 10000,
        ]);
        $sale->items()->create([
            'product_id' => $this->stock->product_id, 'product_name_snapshot' => 'Test gift',
            'unit_price_cents' => 10000, 'quantity' => 1,
            'entitlement_snapshot' => ['validity_days' => 365, 'supports_pickup' => true, 'supports_shipping' => true],
        ]);
        return $sale;
    }
}
