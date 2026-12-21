<?php

declare(strict_types=1);

namespace App\Integrations\Notifications;

use App\Exceptions\NotificationDeliveryUnknown;
use App\Exceptions\NotificationRejected;
use App\Contracts\NotificationChannel;
use App\Models\NotificationOutbox;
use App\Models\NotificationSubscription;
use App\Models\RedemptionOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** WeChat mini program subscription message transport, not registered by default. */
final class WechatSubscriptionChannel implements NotificationChannel
{
    public function key(): string
    {
        return 'wechat_subscription';
    }

    public function send(NotificationOutbox $intent, array $credentials): array
    {
        if ($intent->channel !== $this->key()) throw new NotificationRejected('Notification channel mismatch.');
        $order = RedemptionOrder::query()->with('product')->findOrFail($intent->redemption_order_id);
        $subscription = NotificationSubscription::query()
            ->where('redemption_order_id', $order->id)->where('channel', $this->key())->whereNull('revoked_at')->first();
        if (! $subscription) throw new NotificationRejected('Recipient notification consent is missing.');
        $templateId = $credentials[$this->templateField($intent->event_type)] ?? '';
        $consents = $subscription->consents ?? [];
        if (! is_string($templateId) || ! preg_match('/^[A-Za-z0-9_-]{6,80}$/', $templateId)
            || ($consents[$templateId] ?? null) !== 'accept') throw new NotificationRejected('Notification consent or template is missing.');
        $mapping = $this->decodeMapping($credentials[$this->templateField($intent->event_type).'_data'] ?? '');
        $data = [];
        foreach ($mapping as $field => $logical) {
            $value = $this->logicalValue($logical, $order, $intent);
            if (! is_string($value) || $value === '' || mb_strlen($value) > 60) throw new NotificationRejected('Notification template value is invalid.');
            $data[$field] = ['value' => $value];
        }
        if ($data === []) throw new NotificationRejected('Notification template mapping is empty.');
        $token = $this->accessToken($credentials);
        try {
            $response = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->post(
                'https://api.weixin.qq.com/cgi-bin/message/subscribe/send?access_token='.rawurlencode($token),
                ['touser' => $subscription->recipient_identifier, 'template_id' => $templateId,
                    'page' => 'pages/index/index?orderNo='.rawurlencode($order->order_no), 'data' => $data],
            );
        } catch (\Throwable) {
            throw new NotificationDeliveryUnknown('Notification delivery result is unknown.');
        }
        if (! $response->successful() || strlen($response->body()) > 8192) throw new NotificationDeliveryUnknown('Notification delivery result is unknown.');
        try { $payload = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new NotificationDeliveryUnknown('Notification delivery result is unknown.'); }
        if (! is_int($payload['errcode'] ?? null)) throw new NotificationDeliveryUnknown('Notification delivery result is unknown.');
        if ($payload['errcode'] !== 0) throw new NotificationRejected('Notification provider rejected the message.');
        return ['provider_message_id' => null];
    }

    private function accessToken(array $credentials): string
    {
        $cacheKey = 'wechat-subscription-access-token:'.hash('sha256', ($credentials['app_id'] ?? '').'|'.($credentials['app_secret'] ?? ''));
        $encrypted = Cache::get($cacheKey);
        if (is_string($encrypted)) {
            try {
                $cached = Crypt::decryptString($encrypted);
                if (preg_match('/^[A-Za-z0-9_-]{16,512}$/', $cached)) return $cached;
            } catch (\Throwable) {
                Cache::forget($cacheKey);
            }
        }
        try {
            $response = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->get(
                'https://api.weixin.qq.com/cgi-bin/token', ['grant_type' => 'client_credential', 'appid' => $credentials['app_id'] ?? '', 'secret' => $credentials['app_secret'] ?? ''],
            );
        } catch (\Throwable) { throw new NotificationDeliveryUnknown('Notification token result is unknown.'); }
        if (! $response->successful() || strlen($response->body()) > 8192) throw new NotificationDeliveryUnknown('Notification token result is unknown.');
        $payload = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        $token = $payload['access_token'] ?? null;
        $expires = (int) ($payload['expires_in'] ?? 0);
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9_-]{16,512}$/', $token) || $expires < 120) throw new NotificationRejected('Notification token was rejected.');
        Cache::put($cacheKey, Crypt::encryptString($token), now()->addSeconds(max(60, $expires - 120)));
        return $token;
    }

    private function templateField(string $event): string
    {
        return match ($event) {
            'ready_for_pickup' => 'template_ready',
            'shipment_created' => 'template_shipped',
            'shipping_surcharge_required' => 'template_payment',
            default => throw new NotificationRejected('Notification event is not approved.'),
        };
    }

    /** @return array<string, string> */
    private function decodeMapping(mixed $json): array
    {
        if (! is_string($json) || strlen($json) > 2000) throw new NotificationRejected('Notification template mapping is invalid.');
        $value = json_decode($json, true);
        if (! is_array($value) || array_is_list($value) || count($value) > 8) throw new NotificationRejected('Notification template mapping is invalid.');
        foreach ($value as $field => $logical) {
            if (! is_string($field) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,30}$/', $field)
                || ! is_string($logical) || ! in_array($logical, ['product_name', 'event_time', 'status', 'tracking_number', 'surcharge_due'], true)) {
                throw new NotificationRejected('Notification template mapping is invalid.');
            }
        }
        return $value;
    }

    private function logicalValue(string $logical, RedemptionOrder $order, NotificationOutbox $intent): string
    {
        return match ($logical) {
            'product_name' => (string) ($order->product?->name ?? '礼品订单'),
            'event_time' => $intent->created_at?->format('Y-m-d H:i'),
            'status' => match ($order->status) {
                'ready_for_pickup' => '待到店自提', 'shipped' => '已发货', 'awaiting_surcharge_payment' => '待支付补差价', default => $order->status,
            },
            'tracking_number' => (string) ($order->tracking_number ?? ''),
            'surcharge_due' => '¥'.number_format(((int) $order->surcharge_due_cents - (int) $order->surcharge_paid_cents) / 100, 2),
        };
    }
}
