<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\NotificationOutboxService;
use Illuminate\Console\Command;
use RuntimeException;

final class NotificationOutboxCommand extends Command
{
    protected $signature = 'notifications:outbox
        {action : preview, retry, resolve-unknown, or dispatch}
        {id? : Notification outbox ID, required for retry/resolve-unknown}
        {--outcome= : Required for resolve-unknown: retry only after provider confirms non-delivery, or skip}
        {--limit=50 : Maximum rows for preview/dispatch}
        {--dry-run : Preview dispatch candidates only; not supported for retry}';

    protected $description = 'Inspect notification outbox; delivery remains blocked until a reviewed adapter is configured.';

    public function handle(NotificationOutboxService $outbox): int
    {
        $action = (string) $this->argument('action');
        try {
            $limit = (string) $this->option('limit');
            if (! preg_match('/^[1-9][0-9]{0,2}$/', $limit) || (int) $limit > 200) {
                throw new RuntimeException('Limit must be an integer between 1 and 200.');
            }
            if ($action !== 'retry' && $this->argument('id') !== null) {
                throw new RuntimeException('An outbox ID is only supported for retry.');
            }
            if ($action === 'retry' && $this->option('dry-run')) {
                throw new RuntimeException('Retry does not support --dry-run; use preview to inspect without changes.');
            }
            if ($action !== 'resolve-unknown' && $this->option('outcome') !== null) {
                throw new RuntimeException('--outcome is only supported for resolve-unknown.');
            }
            return match ($action) {
                'preview' => $this->preview($outbox),
                'retry' => $this->retry($outbox),
                'resolve-unknown' => $this->resolveUnknown($outbox),
                'dispatch' => $this->dispatch($outbox),
                default => $this->invalidAction(),
            };
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }

    private function preview(NotificationOutboxService $outbox): int
    {
        $this->line(json_encode([
            'summary' => $outbox->summary(),
            'ready' => $outbox->preview((int) $this->option('limit')),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }

    private function retry(NotificationOutboxService $outbox): int
    {
        $input = $this->argument('id');
        $id = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new RuntimeException('Retry requires a positive integer notification outbox ID.');
        $outbox->retry($id);
        $this->info('Notification intent requeued: '.$id);
        return self::SUCCESS;
    }

    private function dispatch(NotificationOutboxService $outbox, ?\App\Services\NotificationDispatchService $dispatcher = null): int
    {
        if ($this->option('dry-run')) {
            $this->line(json_encode($outbox->preview((int) $this->option('limit')), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        if (! $dispatcher) $dispatcher = app(\App\Services\NotificationDispatchService::class);
        $result = $dispatcher->dispatch((int) $this->option('limit'));
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }

    private function resolveUnknown(NotificationOutboxService $outbox): int
    {
        $input = $this->argument('id');
        $id = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $outcome = (string) $this->option('outcome');
        if ($id === false || ! in_array($outcome, ['retry', 'skip'], true)) {
            throw new RuntimeException('resolve-unknown requires an ID and --outcome=retry|skip; retry only after confirming non-delivery with the provider.');
        }
        $outbox->resolveUnknown($id, $outcome);
        $this->info('Unknown notification resolved: '.$id.' ('.$outcome.')');
        return self::SUCCESS;
    }

    private function invalidAction(): int
    {
        $this->error('Action must be preview, retry, or dispatch.');
        return self::INVALID;
    }
}
