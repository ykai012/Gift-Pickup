<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class VoucherAttemptLocked extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Voucher verification is temporarily locked.');
    }
}
