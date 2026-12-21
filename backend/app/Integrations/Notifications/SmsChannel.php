<?php

declare(strict_types=1);

namespace App\Integrations\Notifications;

use App\Exceptions\NotificationDeliveryUnknown;
use App\Exceptions\NotificationRejected;
use App\Contracts\NotificationChannel;
use App\Models\NotificationOutbox;
use App\Models\NotificationSubscription;
use App\Models\RedemptionOrder;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Tencent Cloud TC3-HMAC-SHA256 and Alibaba Cloud RPC-HMAC-SHA1 SMS transport. */
final class SmsChannel implements NotificationChannel
{
    public function __construct(private readonly string $provider)
    {
        if (! in_array($provider, ['tencent_cloud', 'aliyun_sms'], true)) throw new RuntimeException('Unsupported SMS provider.');
    }

    public function key(): string { return $this->provider; }

    public function send(NotificationOutbox $intent, array $credentials): array
    {
        if ($intent->channel !== 'sms') throw new NotificationRejected('Notification channel mismatch.');
        $order = RedemptionOrder::query()->with('product')->findOrFail($intent->redemption_order_id);
        $subscription = NotificationSubscription::query()->where('redemption_order_id', $order->id)
            ->where('channel', 'sms')->whereNull('revoked_at')->first();
        if (! $subscription || ! ($subscription->consents['sms'] ?? false)) throw new NotificationRejected('SMS consent is missing.');
        $phone = $subscription->recipient_identifier;
        if (! is_string($phone) || ! preg_match('/^1\d{10}$/', $phone)) throw new NotificationRejected('SMS recipient is invalid.');
        $field = match ($intent->event_type) {
            'ready_for_pickup' => 'template_ready',
            'shipment_created' => 'template_shipped',
            'shipping_surcharge_required' => 'template_payment',
            default => throw new NotificationRejected('SMS event is not approved.'),
        };
        $template = $credentials[$field] ?? '';
        $mappingJson = $credentials[$field.'_data'] ?? '';
        $mapping = is_string($mappingJson) ? json_decode($mappingJson, true) : null;
        if (! is_string($template) || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $template)
            || ! is_array($mapping) || array_is_list($mapping) || $mapping === [] || count($mapping) > 8) {
            throw new NotificationRejected('SMS template is not configured.');
        }
        $params = [];
        foreach ($mapping as $name => $logical) {
            if (! is_string($name) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,30}$/', $name)
                || ! is_string($logical) || ! in_array($logical, ['product_name', 'event_time', 'status', 'tracking_number', 'surcharge_due'], true)) {
                throw new NotificationRejected('SMS template mapping is invalid.');
            }
            $value = match ($logical) {
                'product_name' => (string) ($order->product?->name ?? '礼品订单'),
                'event_time' => $intent->created_at?->format('Y-m-d H:i') ?? '',
                'status' => match ($order->status) {
                    'ready_for_pickup' => '待到店自提', 'shipped' => '已发货', 'awaiting_surcharge_payment' => '待支付补差价', default => '',
                },
                'tracking_number' => (string) ($order->tracking_number ?? ''),
                'surcharge_due' => number_format(((int) $order->surcharge_due_cents - (int) $order->surcharge_paid_cents) / 100, 2),
            };
            if ($value === '' || mb_strlen($value) > 60) throw new NotificationRejected('SMS template value is invalid.');
            $params[$name] = $value;
        }
        try {
            return $this->provider === 'tencent_cloud'
                ? $this->sendTencent($phone, $template, $params, $credentials)
                : $this->sendAliyun($phone, $template, $params, $credentials);
        } catch (NotificationDeliveryUnknown|NotificationRejected $error) {
            throw $error;
        } catch (\Throwable) {
            throw new NotificationDeliveryUnknown('SMS delivery result is unknown.');
        }
    }

    private function sendTencent(string $phone, string $template, array $params, array $credentials): array
    {
        foreach (['access_key_id', 'access_key_secret', 'sms_sdk_app_id', 'sign_name', 'region'] as $name) {
            if (empty($credentials[$name])) throw new NotificationRejected('Tencent SMS configuration is incomplete.');
        }
        $host = 'sms.tencentcloudapi.com';
        $service = 'sms';
        $action = 'SendSms';
        $version = '2021-01-11';
        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $payload = json_encode([
            'PhoneNumberSet' => ['+86'.$phone], 'SmsSdkAppId' => $credentials['sms_sdk_app_id'],
            'SignName' => $credentials['sign_name'], 'TemplateId' => $template, 'TemplateParamSet' => $params,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $canonicalHeaders = "content-type:application/json; charset=utf-8\nhost:$host\nx-tc-action:sendSms\n";
        $canonical = "POST\n/\n\n$canonicalHeaders\ncontent-type;host;x-tc-action\n".hash('sha256', $payload);
        $scope = "$date/$service/tc3_request";
        $toSign = "TC3-HMAC-SHA256\n$timestamp\n$scope\n".hash('sha256', $canonical);
        $secretDate = hash_hmac('sha256', $date, 'TC3'.$credentials['access_key_secret'], true);
        $secretService = hash_hmac('sha256', $service, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature = hash_hmac('sha256', $toSign, $secretSigning);
        $response = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->withHeaders([
            'Authorization' => "TC3-HMAC-SHA256 Credential={$credentials['access_key_id']}/$scope, SignedHeaders=content-type;host;x-tc-action, Signature=$signature",
            'Content-Type' => 'application/json; charset=utf-8', 'Host' => $host, 'X-TC-Action' => $action,
            'X-TC-Timestamp' => (string) $timestamp, 'X-TC-Version' => $version, 'X-TC-Region' => $credentials['region'],
        ])->withBody($payload, 'application/json')->post('https://'.$host.'/');
        if (! $response->successful() || strlen($response->body()) > 8192) throw new NotificationDeliveryUnknown('SMS delivery result is unknown.');
        $body = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        $result = $body['Response']['SendStatusSet'][0] ?? null;
        if (! is_array($result) || ! is_string($result['Code'] ?? null)) throw new NotificationDeliveryUnknown('SMS delivery result is unknown.');
        if ($result['Code'] !== 'Ok') throw new NotificationRejected('Tencent SMS rejected the message.');
        return ['provider_message_id' => $result['SerialNo'] ?? null];
    }

    private function sendAliyun(string $phone, string $template, array $params, array $credentials): array
    {
        foreach (['access_key_id', 'access_key_secret', 'sign_name'] as $name) if (empty($credentials[$name])) throw new NotificationRejected('Alibaba SMS configuration is incomplete.');
        $query = [
            'AccessKeyId' => $credentials['access_key_id'], 'Action' => 'SendSms', 'Format' => 'JSON',
            'PhoneNumbers' => $phone, 'RegionId' => 'cn-hangzhou', 'SignName' => $credentials['sign_name'],
            'SignatureMethod' => 'HMAC-SHA1', 'SignatureNonce' => bin2hex(random_bytes(16)),
            'SignatureVersion' => '1.0', 'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'Version' => '2017-05-25',
            'TemplateCode' => $template, 'TemplateParam' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        ksort($query);
        $canonical = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $stringToSign = 'POST&%2F&'.rawurlencode($canonical);
        $query['Signature'] = base64_encode(hash_hmac('sha1', $stringToSign, $credentials['access_key_secret'].'&', true));
        $response = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->asForm()
            ->post('https://dysmsapi.aliyuncs.com/', $query);
        if (! $response->successful() || strlen($response->body()) > 8192) throw new NotificationDeliveryUnknown('SMS delivery result is unknown.');
        $body = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        if (($body['Code'] ?? '') !== 'OK') throw new NotificationRejected('Alibaba SMS rejected the message.');
        return ['provider_message_id' => $body['BizId'] ?? null];
    }
}
