<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PaymentReconciliationService;
use Illuminate\Console\Command;

final class PaymentOperationsCommand extends Command
{
    protected $signature = 'payments:operate {action : query-payment, submit-refund, or query-refund} {number : Local payment/refund number}';
    protected $description = 'Query verified payment results or submit a cancellation refund through a registered provider.';

    public function handle(PaymentReconciliationService $operations): int
    {
        $number = (string) $this->argument('number');
        if (! preg_match('/^[A-Za-z0-9_-]{8,48}$/', $number)) return self::INVALID;
        try {
            $status = match ((string) $this->argument('action')) {
                'query-payment' => $operations->reconcilePayment($number),
                'submit-refund' => $operations->submitRefund($number),
                'query-refund' => $operations->reconcileRefund($number),
                default => throw new \RuntimeException('Unsupported payment operation.'),
            };
            $this->info('Status: '.$status);
            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Operation not completed. Retain the original payment/refund number and check configuration or reconcile its result.');
            return self::FAILURE;
        }
    }
}
