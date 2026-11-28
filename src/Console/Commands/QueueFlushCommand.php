<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Queue\Queue;

/**
 * queue:flush — deletes every failed job.
 */
final class QueueFlushCommand extends Command
{
    public string $signature = 'queue:flush';
    public string $description = 'Deletes all failed jobs';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $this->info(Queue::driver()->flushFailed() . ' failed job(s) deleted.');
        return self::SUCCESS;
    }
}
