<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Queue\Queue;

/**
 * queue:failed — lists the failed jobs (dead letter queue).
 */
final class QueueFailedCommand extends Command
{
    public string $signature = 'queue:failed';
    public string $description = 'Lists the failed jobs';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $failed = Queue::driver()->failed();
        if ($failed === []) {
            $this->info('No failed jobs.');
            return self::SUCCESS;
        }

        $rows = array_map(static function (array $f): array {
            $envelope = json_decode($f['payload'], true);
            return [
                $f['id'],
                $f['queue'],
                is_array($envelope) ? ($envelope['class'] ?? '?') : '?',
                date('Y-m-d H:i:s', $f['failed_at']),
                mb_strimwidth(strtok($f['exception'], "\n") ?: '', 0, 80, '…'),
            ];
        }, $failed);
        $this->table(['ID', 'Queue', 'Job', 'Failed at', 'Error'], $rows);
        return self::SUCCESS;
    }
}
