<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\NotificationOutbox;

interface NotificationChannel
{
    public function key(): string;

    /** @param array<string, string> $credentials @return array{provider_message_id: ?string} */
    public function send(NotificationOutbox $intent, array $credentials): array;
}
