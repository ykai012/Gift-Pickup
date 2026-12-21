<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LogisticsProvider;
use App\Contracts\NotificationChannel;
use App\Contracts\PaymentProvider;
use RuntimeException;

/**
 * Central adapter boundary. Provider SDKs must be registered here only after
 * their credentials, callback verification, idempotency and failure handling
 * have been reviewed. Constructor injection supports isolated contract tests;
 * no runtime configuration can name or instantiate arbitrary adapter classes.
 */
final class IntegrationAdapterRegistry
{
    /** @param array<string, PaymentProvider> $payments @param array<string, NotificationChannel> $notifications @param array<string, LogisticsProvider> $logistics */
    public function __construct(
        private readonly array $payments = [],
        private readonly array $notifications = [],
        private readonly array $logistics = [],
    )
    {
    }

    public function isAvailable(string $integrationKey, string $provider): bool
    {
        if (in_array($integrationKey, ['wechat_pay', 'alipay'], true)) {
            return $integrationKey === $provider && isset($this->payments[$provider]);
        }
        if ($integrationKey === 'wechat_subscription') return $provider === 'wechat_subscription' && isset($this->notifications[$provider]);
        if ($integrationKey === 'sms') return in_array($provider, ['tencent_cloud', 'aliyun_sms'], true) && isset($this->notifications[$provider]);
        if ($integrationKey === 'logistics') return $provider === 'kuaidi100' && isset($this->logistics[$provider]);
        return false;
    }

    public function payment(string $provider): PaymentProvider
    {
        return $this->payments[$provider] ?? throw new \App\Exceptions\PaymentUnavailable('No reviewed payment adapter is registered.');
    }

    public function notification(string $channel): NotificationChannel
    {
        return $this->notifications[$channel] ?? throw new RuntimeException('No reviewed notification adapter is registered.');
    }

    public function logistics(string $provider): LogisticsProvider
    {
        return $this->logistics[$provider] ?? throw new RuntimeException('No reviewed logistics adapter is registered.');
    }
}
