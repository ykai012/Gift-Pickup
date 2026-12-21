<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Payment;
use App\Models\Refund;

interface PaymentProvider
{
    public function key(): string;

    /** Return only short-lived client parameters; never return provider credentials.
     * @param array<string, string> $credentials
     * @return array{client_parameters: array<string, string>, expires_at: string}
     */
    public function createPrepay(Payment $payment, array $credentials): array;

    /** @param array<string, string> $credentials @return array<string, mixed> */
    public function createRefund(Refund $refund, array $credentials): array;

    /** @param array<string, string> $headers @param array<string, string> $credentials @return array<string, mixed> */
    public function verifyAndParseCallback(string $rawBody, array $headers, array $credentials): array;

    /** @param array<string, string> $credentials @return array<string, mixed> */
    public function queryPayment(Payment $payment, array $credentials): array;

    /** @param array<string, string> $credentials @return array<string, mixed> */
    public function queryRefund(Refund $refund, array $credentials): array;
}
