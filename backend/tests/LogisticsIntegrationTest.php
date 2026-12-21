<?php

declare(strict_types=1);

namespace Tests;

use App\Integrations\Logistics\Kuaidi100Provider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\FakeLogisticsProvider;
use PHPUnit\Framework\TestCase;

final class LogisticsIntegrationTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require __DIR__.'/../bootstrap/app.php';
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(str_repeat('l', 32)),
            'security.voucher_hmac_keys' => [1 => str_repeat('v', 64)],
            'security.voucher_hmac_current_version' => 1,
            'security.order_access_hmac_key' => str_repeat('o', 64),
            'shipping.mainland_enabled' => true, 'shipping.regions' => ['浙江省' => ['杭州市' => ['西湖区']]]]);
        $kernel->call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        $this->app->make('db')->disconnect();
        HandleExceptions::flushState($this);
        $this->app->flush();
        parent::tearDown();
    }

    public function test_kuaidi100_signature_fixed_host_and_normalized_tracks(): void
    {
        $credentials = ['customer_code' => 'customer-0001', 'api_key' => 'kuaidi-secret-key'];
        Http::fake(function ($request) use ($credentials) {
            self::assertSame('https://poll.kuaidi100.com/poll/query.do', $request->url());
            $body = $request->data();
            $param = json_decode($body['param'], true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('shunfeng', $param['com']);
            self::assertSame('123456789012', $param['num']);
            self::assertSame('6789', $param['phone']);
            self::assertSame(strtoupper(md5($body['param'].$credentials['api_key'].$credentials['customer_code'])), $body['sign']);
            self::assertFalse($param['needCourierInfo']);
            return Http::response(['returnCode' => '200', 'result' => true, 'com' => 'shunfeng', 'nu' => '123456789012',
                'state' => '3', 'data' => [
                    ['time' => '2026-12-14 12:00:00', 'ftime' => '2026-12-14 12:00:00', 'status' => '签收', 'context' => '已签收'],
                ]], 200);
        });
        $result = (new Kuaidi100Provider())->query('shunfeng', '123456789012', '6789', $credentials);
        self::assertSame('3', $result['status']);
        self::assertSame('已签收', $result['tracks'][0]['context']);
        Http::assertSentCount(1);
    }

    public function test_logistics_service_requires_shipped_order_masks_pii_and_caches_queries(): void
    {
        $store = \App\Models\Store::query()->create(['code' => 'SHIP', 'name' => 'Shipping store', 'status' => 'active']);
        $product = \App\Models\Product::query()->create(['sku' => 'SHIP', 'name' => 'Gift', 'price_cents' => 1000, 'status' => 'active']);
        \App\Models\InventoryBalance::query()->create(['store_id' => $store->id, 'product_id' => $product->id, 'on_hand' => 1, 'reserved' => 0]);
        $voucherCode = $this->app->make(\App\Services\VoucherCodeService::class);
        $secret = $voucherCode->generate();
        $voucher = \App\Models\GiftVoucher::query()->create([
            'public_code' => 'ABCDEFGH2345', 'code_digest' => $voucherCode->digest($secret, 1), 'hmac_key_version' => 1,
            'product_id' => $product->id, 'status' => 'active', 'entitlement_snapshot' => ['supports_shipping' => true, 'supports_pickup' => false],
        ]);
        config(['shipping.mainland_enabled' => true, 'shipping.regions' => ['浙江省' => ['杭州市' => ['西湖区']]]]);
        $redemptions = $this->app->make(\App\Services\RedemptionService::class);
        $created = $redemptions->create($voucher->public_code, $secret, [
            'recipient_name' => '杨凯', 'recipient_phone' => '13800000000', 'delivery_method' => 'shipping',
            'store_id' => null, 'shipping_address' => '{"province":"浙江省","city":"杭州市","district":"西湖区","detail":"湖滨路 1 号"}',
        ], null, 'shipping-test-idempotency');
        $redemptions->prepare($created['order_no']);
        $redemptions->quoteShipping($created['order_no'], 1000);
        $redemptions->ship($created['order_no'], 'shunfeng', '123456789012');
        $order = \App\Models\RedemptionOrder::query()->where('order_no', $created['order_no'])->firstOrFail();
        self::assertSame('杨凯', $order->recipient_name);
        $adapter = new FakeLogisticsProvider();
        $this->app->instance(\App\Services\IntegrationAdapterRegistry::class,
            new \App\Services\IntegrationAdapterRegistry([], [], ['kuaidi100' => $adapter]));
        \App\Models\IntegrationConfig::query()->create(['integration_key' => 'logistics', 'enabled' => true,
            'settings' => ['provider' => 'kuaidi100', 'customer_code' => 'customer-0001', 'api_key' => 'secret-key']]);
        $service = $this->app->make(\App\Services\LogisticsQueryService::class);
        try { $service->query($order->fresh()->forceFill(['status' => 'awaiting_weight'])); self::fail('Unshipped tracking must be blocked.'); }
        catch (\RuntimeException) { self::assertSame(0, $adapter->calls); }
        $tracks = $service->query($order);
        self::assertSame('运输中', $tracks['tracks'][0]['status']);
        self::assertStringNotContainsString('杨凯', $tracks['tracks'][0]['context']);
        self::assertStringNotContainsString('13800000000', $tracks['tracks'][0]['context']);
        self::assertStringNotContainsString('西湖区', $tracks['tracks'][0]['context']);
        self::assertSame(['shunfeng', '123456789012', '0000'], $adapter->last);
        self::assertSame($tracks, $service->query($order));
        self::assertSame(1, $adapter->calls);
    }
}
