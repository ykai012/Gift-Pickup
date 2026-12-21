<?php

declare(strict_types=1);

namespace Tests;

use App\Models\GiftVoucher;
use App\Models\InventoryBalance;
use App\Models\PreprintedCard;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Staff;
use App\Models\Store;
use App\Models\VoucherPrintBatch;
use App\Services\ManualSaleService;
use App\Services\PreprintedCardService;
use App\Services\RedemptionService;
use App\Services\SaleVoucherIssuanceService;
use App\Services\VoucherCodeService;
use App\Services\VoucherVerificationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class PreprintedCardTest extends TestCase
{
    private Application $app;
    private Staff $admin;
    private Staff $clerk;
    private Store $store;
    private Store $other;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require __DIR__ . '/../bootstrap/app.php';
        $kernel = $this->app->make(Kernel::class);
        $kernel->bootstrap();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'app.key' => 'base64:' . base64_encode(str_repeat('t', 32)),
            'app.debug' => false, 'security.voucher_hmac_keys' => [1 => str_repeat('v', 64)],
            'security.voucher_hmac_current_version' => 1, 'security.order_access_hmac_key' => str_repeat('o', 64)]);
        $kernel->call('migrate', ['--force' => true]);
        $this->store = Store::query()->create(['code' => 'CARD', 'name' => 'Card store', 'status' => 'active']);
        $this->other = Store::query()->create(['code' => 'OTHER', 'name' => 'Other store', 'status' => 'active']);
        $this->admin = Staff::query()->create(['username' => 'admin', 'name' => 'Admin', 'role' => 'admin', 'status' => 'active', 'password' => 'test password']);
        $this->clerk = Staff::query()->create(['username' => 'clerk', 'name' => 'Clerk', 'role' => 'clerk', 'status' => 'active', 'password' => 'test password', 'store_id' => $this->store->id]);
        $this->product = Product::query()->create(['sku' => 'GIFT', 'name' => 'Gift', 'price_cents' => 10000, 'status' => 'active', 'supports_pickup' => true]);
        InventoryBalance::query()->create(['store_id' => $this->store->id, 'product_id' => $this->product->id, 'on_hand' => 10, 'reserved' => 0]);
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->disconnect();
        HandleExceptions::flushState($this);
        $this->app->flush();
        parent::tearDown();
    }

    private function http(?Staff $staff, string $path, string $method = 'GET', array $body = []): Response
    {
        $this->app->make('auth')->forgetGuards();
        $request = Request::create('https://example.test/api/staff/v1' . $path, $method, [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));
        if ($staff) $request->headers->set('Authorization', 'Bearer ' . $staff->createToken('test')->plainTextToken);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $response;
    }

    private function card(string $suffix = '00001234', string $secret = '00123456', string $status = 'stocked', ?int $storeId = null): PreprintedCard
    {
        return PreprintedCard::query()->create(['batch_id' => 1, 'suffix' => $suffix,
            'code_digest' => app(VoucherCodeService::class)->digest($secret, 1, $suffix), 'hmac_key_version' => 1,
            'status' => $status, 'store_id' => $storeId ?? $this->store->id]);
    }

    private function sale(): Sale
    {
        $sale = Sale::query()->create(['sale_no' => 'SALE-' . (Sale::query()->count() + 1), 'store_id' => $this->store->id,
            'status' => 'paid', 'paid_at' => now(), 'paid_amount_cents' => 10000]);
        $sale->items()->create(['product_id' => $this->product->id, 'product_name_snapshot' => 'Gift',
            'unit_price_cents' => 10000, 'quantity' => 1, 'entitlement_snapshot' => ['supports_pickup' => true, 'supports_shipping' => false]]);
        return $sale;
    }

    public function test_factory_file_contains_only_suffix_and_eight_digit_secret_and_is_not_replayable(): void
    {
        $response = $this->http($this->admin, '/preprinted-card-batches', 'POST', ['quantity' => 3, 'request_key' => 'factory-request-00001']);
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $lines = explode("\n", trim(substr($response->getContent(), 3)));
        self::assertSame(['batch_no', 'suffix', 'secret_code'], str_getcsv(array_shift($lines), ',', '"', ''));
        self::assertCount(3, $lines);
        foreach ($lines as $line) {
            [$batch, $suffix, $secret] = str_getcsv($line, ',', '"', '');
            self::assertMatchesRegularExpression('/^\d{8}$/', $suffix);
            self::assertMatchesRegularExpression('/^\d{8}$/', $secret);
            $card = PreprintedCard::query()->where('suffix', $suffix)->firstOrFail();
            self::assertNull($card->prefix);
            self::assertNull($card->sale_id);
            self::assertSame('awaiting_receipt', $card->status);
            self::assertTrue(app(VoucherCodeService::class)->matches($secret, $card->code_digest, 1, $suffix, false));
        }
        $again = $this->http($this->admin, '/preprinted-card-batches', 'POST', ['quantity' => 3, 'request_key' => 'factory-request-00001']);
        self::assertSame(422, $again->getStatusCode());
        self::assertSame(3, PreprintedCard::query()->count());
        $listing = $this->http($this->admin, '/preprinted-cards')->getContent();
        self::assertStringNotContainsString('code_digest', $listing);
        self::assertStringNotContainsString('prefix', $listing);
        self::assertStringNotContainsString('secret_code', $listing);
        self::assertStringNotContainsString('secret_code', json_encode(DB::table('audit_events')->get()));
        self::assertSame(0, GiftVoucher::query()->count());
    }

    public function test_card_management_and_receipt_require_permissions_and_store_scope(): void
    {
        $card = $this->card(status: 'awaiting_receipt');
        self::assertSame(401, $this->http(null, '/preprinted-cards')->getStatusCode());
        self::assertSame(403, $this->http($this->clerk, '/preprinted-card-batches', 'POST', ['quantity' => 1, 'request_key' => 'factory-clerk-denied'])->getStatusCode());
        self::assertSame(200, $this->http($this->clerk, '/preprinted-card-batches')->getStatusCode());
        self::assertSame(422, $this->http($this->clerk, '/preprinted-cards/receive', 'POST', ['suffix' => $card->suffix, 'store_id' => $this->other->id])->getStatusCode());
        self::assertSame(200, $this->http($this->clerk, '/preprinted-cards/receive', 'POST', ['suffix' => $card->suffix, 'store_id' => $this->store->id])->getStatusCode());
        self::assertSame('stocked', $card->fresh()->status);
        self::assertSame(200, $this->http($this->clerk, '/preprinted-cards/receive', 'POST', ['suffix' => $card->suffix, 'store_id' => $this->store->id])->getStatusCode());
        self::assertSame(1, DB::table('audit_events')->where('event_type', 'cards.received')->count());
        $this->card('00005678', storeId: (int) $this->other->id);
        self::assertSame(1, json_decode($this->http($this->clerk, '/preprinted-cards')->getContent(), true)['data']['total']);
    }

    public function test_print_payload_has_only_prefix_and_activation_is_required_before_redemption(): void
    {
        $card = $this->card();
        $sale = $this->sale();
        $issuance = app(SaleVoucherIssuanceService::class);
        $ticket = $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'prefix-print-request-01', $card->suffix);
        $voucher = GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail();
        $payload = $issuance->consumeBridgePrintPayload($ticket['batch_no'], $this->clerk);
        self::assertSame([['card_prefix' => $card->fresh()->prefix]], $payload['vouchers']);
        self::assertSame($card->fresh()->prefix . '00001234', $voucher->public_code);
        self::assertSame('printing', $voucher->status);
        try {
            app(VoucherVerificationService::class)->verify($voucher->public_code, '00123456');
            self::fail('An unconfirmed print cannot redeem.');
        } catch (RuntimeException) { self::assertSame('printing', $voucher->fresh()->status); }
        $issuance->markBrowserPrinted($ticket['batch_no'], $this->clerk);
        self::assertSame($voucher->public_code, app(VoucherVerificationService::class)->verify($voucher->public_code, '00123456')['public_code']);
        $order = app(RedemptionService::class)->create($voucher->public_code, '00123456', [
            'recipient_name' => 'Recipient', 'recipient_phone' => '13800000000', 'delivery_method' => 'pickup', 'store_id' => $this->store->id,
        ], null, 'preprinted-redemption-01');
        self::assertNotEmpty($order['order_no']);
        self::assertSame('locked', $voucher->fresh()->status);
        self::assertSame(1, \App\Models\RedemptionOrder::query()->count());
    }

    public function test_reprint_keeps_original_prefix_and_does_not_deactivate_an_active_card(): void
    {
        $card = $this->card(); $sale = $this->sale(); $issuance = app(SaleVoucherIssuanceService::class);
        $first = $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'prefix-first-print-01', $card->suffix);
        $one = $issuance->consumeBridgePrintPayload($first['batch_no'], $this->clerk);
        $issuance->markBrowserPrinted($first['batch_no'], $this->clerk);
        $reprint = $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'prefix-reprint-task-01', $card->suffix);
        $two = $issuance->consumeBridgePrintPayload($reprint['batch_no'], $this->clerk);
        self::assertSame($one['vouchers'], $two['vouchers']);
        self::assertSame('reprint', VoucherPrintBatch::query()->where('batch_no', $reprint['batch_no'])->value('purpose'));
        $issuance->markBrowserFailedOrUnknown($reprint['batch_no'], $this->clerk, 'failed', 'printer_error');
        self::assertSame('active', GiftVoucher::query()->where('sale_id', $sale->id)->value('status'));
        $third = $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'prefix-reprint-task-02', $card->suffix);
        self::assertSame($one['vouchers'], $issuance->consumeBridgePrintPayload($third['batch_no'], $this->clerk)['vouchers']);
        $issuance->markBrowserPrinted($third['batch_no'], $this->clerk);
        self::assertSame(1, GiftVoucher::query()->where('sale_id', $sale->id)->count());
    }

    public function test_unreceived_and_cross_store_cards_cannot_be_assigned_and_missing_suffix_is_rejected(): void
    {
        $sale = $this->sale(); $issuance = app(SaleVoucherIssuanceService::class);
        $waiting = $this->card(status: 'awaiting_receipt');
        $elsewhere = $this->card('00005678', storeId: (int) $this->other->id);
        foreach ([$waiting->suffix, $elsewhere->suffix, null] as $suffix) {
            try { $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'invalid-print-task-01', $suffix); self::fail('Invalid card must be rejected.'); }
            catch (RuntimeException) { self::assertSame(0, VoucherPrintBatch::query()->count()); }
        }
        self::assertNull($waiting->fresh()->prefix);
        self::assertSame(0, GiftVoucher::query()->count());
        self::assertSame(422, $this->http($this->clerk, '/sales/' . $sale->id . '/print-batches', 'POST', ['idempotency_key' => 'missing-suffix-request'])->getStatusCode());
    }

    public function test_card_cannot_switch_sale_or_a_sale_switch_cards_and_reversal_retires_card(): void
    {
        $card = $this->card(); $secondCard = $this->card('00005678');
        $sale = $this->sale(); $otherSale = $this->sale(); $issuance = app(SaleVoucherIssuanceService::class);
        $first = $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'card-assignment-task-01', $card->suffix);
        foreach ([[$otherSale, $card], [$sale, $secondCard]] as [$targetSale, $targetCard]) {
            try { $issuance->prepareBridgePrint((int) $targetSale->id, $this->clerk, 'card-assignment-task-02', $targetCard->suffix); self::fail('A sale/card must not be switched.'); }
            catch (RuntimeException) { self::assertNull($secondCard->fresh()->prefix); }
        }
        app(ManualSaleService::class)->reverse((int) $sale->id, $this->admin, 'Sale entry correction');
        self::assertSame('voided', $card->fresh()->status);
        self::assertSame('voided', GiftVoucher::query()->where('sale_id', $sale->id)->value('status'));
        self::assertNull(VoucherPrintBatch::query()->where('batch_no', $first['batch_no'])->value('encrypted_print_payload'));
        self::assertSame('cancelled', $sale->fresh()->status);
    }

    public function test_scratched_samples_are_retired_even_when_secret_mismatches(): void
    {
        $good = $this->card(); $bad = $this->card('00005678');
        $service = app(PreprintedCardService::class);
        self::assertTrue($service->retire($good->suffix, $this->admin, 'Factory sample inspection', '00123456')['sample_matches']);
        self::assertFalse($service->retire($bad->suffix, $this->admin, 'Factory sample mismatch', '99999999')['sample_matches']);
        self::assertSame('voided', $good->fresh()->status);
        self::assertSame('voided', $bad->fresh()->status);
        self::assertStringNotContainsString('00123456', json_encode(DB::table('audit_events')->get()));
    }

    public function test_wrong_card_secret_uses_shared_lockout_and_incomplete_id_cannot_verify(): void
    {
        $card = $this->card(); $sale = $this->sale(); $issuance = app(SaleVoucherIssuanceService::class);
        $ticket = $issuance->prepareBridgePrint((int) $sale->id, $this->clerk, 'lockout-print-task-01', $card->suffix);
        $issuance->consumeBridgePrintPayload($ticket['batch_no'], $this->clerk);
        $issuance->markBrowserPrinted($ticket['batch_no'], $this->clerk);
        $voucher = GiftVoucher::query()->where('sale_id', $sale->id)->firstOrFail();
        try { app(VoucherVerificationService::class)->verify($card->suffix, '00123456'); self::fail('A suffix alone is not a full card number.'); }
        catch (RuntimeException) { self::assertSame(0, DB::table('voucher_verification_attempts')->count()); }
        for ($i = 0; $i < 5; $i++) {
            try { app(VoucherVerificationService::class)->verify($voucher->public_code, '99999999'); self::fail('Wrong secret must fail.'); }
            catch (RuntimeException) { /* expected */ }
        }
        self::assertSame(5, (int) DB::table('voucher_verification_attempts')->where('voucher_id', $voucher->id)->value('failed_attempts'));
        $this->expectException(\App\Exceptions\VoucherAttemptLocked::class);
        app(RedemptionService::class)->create($voucher->public_code, '00123456', [
            'recipient_name' => 'Recipient', 'recipient_phone' => '13800000000', 'delivery_method' => 'pickup', 'store_id' => $this->store->id,
        ], null, 'locked-redemption-task');
    }

    public function test_retiring_batch_only_retires_unassigned_cards(): void
    {
        $service = app(PreprintedCardService::class);
        $batch = $service->generate(3, 'retire-batch-request-01', $this->admin);
        $rows = $batch['rows'];
        $service->receive($rows[0]['suffix'], (int) $this->store->id, $this->clerk);
        $service->receive($rows[1]['suffix'], (int) $this->store->id, $this->clerk);
        $sale = $this->sale();
        app(SaleVoucherIssuanceService::class)->prepareBridgePrint((int) $sale->id, $this->clerk, 'retire-batch-print-01', $rows[0]['suffix']);
        $batchId = (int) DB::table('preprinted_card_batches')->where('batch_no', $batch['batch_no'])->value('id');
        $response = $this->http($this->admin, '/preprinted-card-batches/' . $batchId . '/retire', 'POST', ['reason' => 'Factory batch file lost']);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(2, json_decode($response->getContent(), true)['data']['retired_count']);
        self::assertSame('assigned', PreprintedCard::query()->where('suffix', $rows[0]['suffix'])->value('status'));
        self::assertSame(2, PreprintedCard::query()->where('status', 'voided')->count());
    }

}
