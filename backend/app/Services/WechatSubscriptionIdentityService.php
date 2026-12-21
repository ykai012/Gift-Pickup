<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PaymentUnavailable;
use App\Models\NotificationSubscription;
use App\Models\RedemptionOrder;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class WechatSubscriptionIdentityService
{
    public function __construct(
        private readonly IntegrationConfigService $configs,
        private readonly IntegrationAdapterRegistry $adapters,
    ) {
    }

    /** @param array<string, string> $consents */
    public function register(RedemptionOrder $order, string $code, array $consents): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{8,256}$/', $code) || $consents === []) {
            throw new RuntimeException('Subscription authorization is invalid.');
        }
        foreach ($consents as $templateId => $status) {
            if (! is_string($templateId) || ! preg_match('/^[A-Za-z0-9_-]{6,80}$/', $templateId)
                || ! is_string($status) || ! in_array($status, ['accept', 'reject'], true)) {
                throw new RuntimeException('Subscription authorization is invalid.');
            }
        }
        if (! $this->adapters->isAvailable('wechat_subscription', 'wechat_subscription')) {
            throw new PaymentUnavailable('Subscription message adapter is unavailable.');
        }
        $credentials = $this->configs->credentialsForAdapter('wechat_subscription', 'wechat_subscription');
        if (empty($credentials['app_id']) || empty($credentials['app_secret'])) throw new RuntimeException('Subscription configuration is incomplete.');
        $response = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->get(
            'https://api.weixin.qq.com/sns/jscode2session',
            ['appid' => $credentials['app_id'], 'secret' => $credentials['app_secret'], 'js_code' => $code, 'grant_type' => 'authorization_code'],
        );
        if (! $response->successful() || strlen($response->body()) > 8192) throw new RuntimeException('Subscription identity exchange failed.');
        $payload = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        $openid = $payload['openid'] ?? null;
        if (! is_string($openid) || ! preg_match('/^[A-Za-z0-9_-]{8,128}$/', $openid)) throw new RuntimeException('Subscription identity exchange failed.');
        NotificationSubscription::query()->updateOrCreate(
            ['redemption_order_id' => $order->id, 'channel' => 'wechat_subscription'],
            ['recipient_identifier' => $openid, 'consents' => $consents, 'granted_at' => now(), 'revoked_at' => null],
        );
    }

    public function registerSms(RedemptionOrder $order, bool $consented): void
    {
        if (! $consented) {
            NotificationSubscription::query()->where('redemption_order_id', $order->id)->where('channel', 'sms')
                ->update(['revoked_at' => now()]);
            return;
        }
        NotificationSubscription::query()->updateOrCreate(
            ['redemption_order_id' => $order->id, 'channel' => 'sms'],
            ['recipient_identifier' => $order->recipient_phone, 'consents' => ['sms' => true], 'granted_at' => now(), 'revoked_at' => null],
        );
    }
}
