<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\NotificationChannel;
use App\Models\NotificationOutbox;

final class FakeNotificationChannel implements NotificationChannel
{
    public int $calls = 0;
    public ?\Throwable $failure = null;
    public function key(): string { return 'wechat_subscription'; }
    public function send(NotificationOutbox $intent, array $credentials): array
    {
        $this->calls++;
        if ($this->failure) throw $this->failure;
        return ['provider_message_id' => 'fake-msg-00001'];
    }
}
