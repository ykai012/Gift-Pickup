<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\IntegrationConfig;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IntegrationConfigService
{
    /** @var array<string, array{label: string, provider: list<string>, fields: array<string, array{label: string, type: string, secret?: bool, max?: int}>}> */
    private const DEFINITIONS = [
        'wechat_pay' => [
            'label' => '微信支付', 'provider' => ['wechat_pay'],
            'fields' => [
                'app_id' => ['label' => '应用 ID', 'type' => 'text', 'max' => 160],
                'merchant_id' => ['label' => '商户号', 'type' => 'text', 'max' => 80],
                'merchant_serial' => ['label' => '商户证书序列号', 'type' => 'text', 'max' => 160],
                'api_v3_key' => ['label' => 'API v3 密钥', 'type' => 'secret', 'secret' => true, 'max' => 64],
                'merchant_private_key' => ['label' => '商户私钥', 'type' => 'secret', 'secret' => true, 'max' => 16000],
                'platform_certificate' => ['label' => '平台证书', 'type' => 'secret', 'secret' => true, 'max' => 16000],
                'platform_public_key_id' => ['label' => '平台公钥 ID', 'type' => 'text', 'max' => 80],
                'platform_public_key' => ['label' => '微信支付公钥', 'type' => 'secret', 'secret' => true, 'max' => 4000],
                'notify_url' => ['label' => '回调地址', 'type' => 'url', 'max' => 300],
            ],
        ],
        'alipay' => [
            'label' => '支付宝', 'provider' => ['alipay'],
            'fields' => [
                'app_id' => ['label' => '应用 ID', 'type' => 'text', 'max' => 160],
                'seller_id' => ['label' => '支付宝收款账号 ID', 'type' => 'text', 'max' => 32],
                'gateway_url' => ['label' => '网关地址', 'type' => 'url', 'max' => 300],
                'merchant_private_key' => ['label' => '应用私钥', 'type' => 'secret', 'secret' => true, 'max' => 16000],
                'alipay_public_key' => ['label' => '支付宝公钥', 'type' => 'secret', 'secret' => true, 'max' => 16000],
                'notify_url' => ['label' => '回调地址', 'type' => 'url', 'max' => 300],
            ],
        ],
        'wechat_subscription' => [
            'label' => '微信小程序订阅消息', 'provider' => ['wechat_subscription'],
            'fields' => [
                'app_id' => ['label' => '小程序 AppID', 'type' => 'text', 'max' => 160],
                'app_secret' => ['label' => '小程序 AppSecret', 'type' => 'secret', 'secret' => true, 'max' => 512],
                 'template_ready' => ['label' => '待自提模板 ID', 'type' => 'text', 'max' => 160],
                 'template_shipped' => ['label' => '已发货模板 ID', 'type' => 'text', 'max' => 160],
                 'template_payment' => ['label' => '补差价模板 ID', 'type' => 'text', 'max' => 160],
                 'template_ready_data' => ['label' => '待自提字段映射 JSON', 'type' => 'text', 'max' => 2000],
                 'template_shipped_data' => ['label' => '已发货字段映射 JSON', 'type' => 'text', 'max' => 2000],
                 'template_payment_data' => ['label' => '补差价字段映射 JSON', 'type' => 'text', 'max' => 2000],
            ],
        ],
        'sms' => [
            'label' => '短信服务', 'provider' => ['tencent_cloud', 'aliyun_sms', 'custom_https'],
            'fields' => [
                'endpoint' => ['label' => 'API 地址', 'type' => 'url', 'max' => 300],
                'access_key_id' => ['label' => 'Access Key ID', 'type' => 'text', 'max' => 200],
                'access_key_secret' => ['label' => 'Access Key Secret', 'type' => 'secret', 'secret' => true, 'max' => 512],
                'sms_sdk_app_id' => ['label' => '短信应用 ID（腾讯云）', 'type' => 'text', 'max' => 80],
                'region' => ['label' => '服务地域（腾讯云）', 'type' => 'text', 'max' => 32],
                'sign_name' => ['label' => '短信签名', 'type' => 'text', 'max' => 80],
                'template_id' => ['label' => '模板 ID', 'type' => 'text', 'max' => 160],
                'template_ready' => ['label' => '待自提模板 ID', 'type' => 'text', 'max' => 160],
                'template_shipped' => ['label' => '已发货模板 ID', 'type' => 'text', 'max' => 160],
                'template_payment' => ['label' => '补差价模板 ID', 'type' => 'text', 'max' => 160],
                'template_ready_data' => ['label' => '待自提模板参数映射 JSON', 'type' => 'text', 'max' => 2000],
                'template_shipped_data' => ['label' => '已发货模板参数映射 JSON', 'type' => 'text', 'max' => 2000],
                'template_payment_data' => ['label' => '补差价模板参数映射 JSON', 'type' => 'text', 'max' => 2000],
            ],
        ],
        'logistics' => [
            'label' => '物流查询', 'provider' => ['kuaidi100', 'custom_https'],
            'fields' => [
                'endpoint' => ['label' => 'API 地址', 'type' => 'url', 'max' => 300],
                'customer_code' => ['label' => '客户编码', 'type' => 'text', 'max' => 200],
                'api_key' => ['label' => 'API 密钥', 'type' => 'secret', 'secret' => true, 'max' => 1000],
                'callback_url' => ['label' => '回调地址（可选）', 'type' => 'url', 'max' => 300],
            ],
        ],
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly IntegrationAdapterRegistry $adapters,
    )
    {
    }

    /** @return array<string, mixed> */
    public function definitions(): array
    {
        return self::DEFINITIONS;
    }

    /** Internal adapter access only; never return this value from a controller. @return array<string, string> */
    public function credentialsForAdapter(string $key, string $provider): array
    {
        $record = IntegrationConfig::query()->where('integration_key', $key)->first();
        $settings = $record?->settings ?? [];
        if (! $record || ! $record->enabled || ($settings['provider'] ?? null) !== $provider
            || ! $this->adapters->isAvailable($key, $provider)) {
            throw new \App\Exceptions\PaymentUnavailable('Integration configuration or adapter is unavailable.');
        }
        unset($settings['provider']);
        foreach ($settings as $field => $value) {
            if (! is_string($field) || ! is_string($value)) unset($settings[$field]);
        }
        return $settings;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $stored = IntegrationConfig::query()->get()->keyBy('integration_key');
        $rows = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $record = $stored->get($key);
            $rows[] = $this->serialize($key, $definition, $record?->settings ?? [], (bool) ($record?->enabled ?? false), $record?->updated_at?->toIso8601String());
        }
        return $rows;
    }

    /** @param array<string, mixed> $input */
    public function update(string $key, array $input, Staff $actor): array
    {
        $definition = self::DEFINITIONS[$key] ?? null;
        if (! $definition) abort(404, '服务配置不存在。');
        $enabled = (bool) ($input['enabled'] ?? false);

        $provider = $input['provider'] ?? $definition['provider'][0];
        if (! is_string($provider) || ! in_array($provider, $definition['provider'], true)) {
            throw ValidationException::withMessages(['provider' => '请选择该服务支持的服务商。']);
        }
        if ($enabled && ! $this->adapters->isAvailable($key, $provider)) {
            throw ValidationException::withMessages(['enabled' => '当前尚未接入并审核此服务适配器，不能启用。']);
        }

        $allowedFields = array_keys($definition['fields']);
        $values = $input['values'] ?? [];
        $clearSecrets = $input['clear_secrets'] ?? [];
        if (! is_array($values) || array_diff(array_keys($values), $allowedFields) !== []) {
            throw ValidationException::withMessages(['values' => '包含未定义的配置字段。']);
        }
        $secretFields = array_keys(array_filter($definition['fields'], static fn (array $meta): bool => ! empty($meta['secret'])));
        if (! is_array($clearSecrets) || ! array_is_list($clearSecrets)
            || array_filter($clearSecrets, static fn ($value): bool => ! is_string($value)) !== []
            || array_diff($clearSecrets, $secretFields) !== []) {
            throw ValidationException::withMessages(['clear_secrets' => '包含未定义的密钥字段。']);
        }
        foreach ($clearSecrets as $field) {
            if (isset($values[$field]) && is_string($values[$field]) && trim($values[$field]) !== '') {
                throw ValidationException::withMessages(['clear_secrets' => '不能同时填写新密钥和清除同一密钥。']);
            }
        }

        return DB::transaction(function () use ($key, $definition, $provider, $values, $clearSecrets, $enabled, $actor): array {
            $record = IntegrationConfig::query()->where('integration_key', $key)->lockForUpdate()->first();
            $before = $record?->settings ?? [];
            $settings = $before;
            if (isset($before['provider']) && $before['provider'] !== $provider) {
                foreach ($definition['fields'] as $field => $meta) {
                    if (! empty($meta['secret'])) unset($settings[$field]);
                }
            }
            $settings['provider'] = $provider;
            $errors = [];
            foreach ($definition['fields'] as $field => $meta) {
                if (! array_key_exists($field, $values)) continue;
                $value = $values[$field];
                if (! is_string($value)) {
                    $errors['values.'.$field] = '字段必须是文本。';
                    continue;
                }
                $value = trim($value);
                if (! empty($meta['secret'])) {
                    if ($value === '') continue; // blank means keep current secret
                    if (strlen($value) > $meta['max']) $errors['values.'.$field] = '密钥内容超过长度限制。';
                    else $settings[$field] = $value;
                } else {
                    if (mb_strlen($value) > $meta['max']) {
                        $errors['values.'.$field] = '字段内容超过长度限制。';
                    } elseif ($value !== '' && $meta['type'] === 'url' && ! $this->isSafeHttpsUrl($value)) {
                        $errors['values.'.$field] = '地址必须是有效的公网 HTTPS URL。';
                    } else {
                        $settings[$field] = $value;
                    }
                }
            }
            foreach ($clearSecrets as $secret) unset($settings[$secret]);
            if ($errors !== []) throw ValidationException::withMessages($errors);
            $record ??= new IntegrationConfig(['integration_key' => $key]);
            $record->settings = $settings;
            $record->enabled = $enabled;
            $record->updated_by_staff_id = $actor->id;
            $record->save();

            $this->audit->record(
                eventType: 'integration.config.updated',
                subjectType: 'integration_config',
                subjectId: (int) $record->id,
                before: $this->auditSnapshot($before),
                after: $this->auditSnapshot($settings),
                staffId: (int) $actor->id,
                ipAddress: request()->ip(),
            );
            return $this->serialize($key, $definition, $settings, $record->enabled, $record->updated_at?->toIso8601String());
        });
    }

    /** @return array<string, mixed> */
    private function serialize(string $key, array $definition, array $settings, bool $enabled, ?string $updatedAt): array
    {
        $fields = [];
        foreach ($definition['fields'] as $field => $meta) {
            $value = $settings[$field] ?? '';
            $fields[$field] = ! empty($meta['secret'])
                ? ['configured' => is_string($value) && $value !== '', 'masked' => $this->mask($value)]
                : ['value' => $value];
        }
        return [
            'key' => $key, 'label' => $definition['label'],
            'provider' => $settings['provider'] ?? $definition['provider'][0],
            'providers' => $definition['provider'], 'enabled' => $enabled,
            'available' => $this->adapters->isAvailable($key, (string) ($settings['provider'] ?? $definition['provider'][0])),
            'field_definitions' => $definition['fields'],
            'fields' => $fields, 'updated_at' => $updatedAt,
        ];
    }

    private function mask(mixed $value): string
    {
        if (! is_string($value) || $value === '') return '';
        // Never reveal an entire short secret; PEM/key material is only marked
        // as present, rather than displaying a fragment of the original value.
        return mb_strlen($value) > 8 && ! str_contains($value, "\n") ? '••••'.mb_substr($value, -4) : '••••';
    }

    private function isSafeHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return false;
        $host = strtolower(rtrim($parts['host'], '.'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) return false;
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) === 1;
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function auditSnapshot(array $settings): array
    {
        $safe = [];
        foreach (['provider', 'app_id', 'merchant_id', 'seller_id', 'merchant_serial', 'platform_public_key_id', 'endpoint', 'gateway_url', 'notify_url', 'sign_name', 'template_id', 'customer_code', 'callback_url'] as $field) {
            if (isset($settings[$field]) && is_string($settings[$field])) $safe[$field] = $settings[$field];
        }
        $safe['secret_fields_configured'] = array_values(array_filter(
            ['api_v3_key', 'merchant_private_key', 'platform_certificate', 'platform_public_key', 'alipay_public_key', 'app_secret', 'access_key_secret', 'api_key'],
            static fn (string $field): bool => isset($settings[$field]) && $settings[$field] !== '',
        ));
        return $safe;
    }
}
