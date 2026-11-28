<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Queue\Queue;

/**
 * queue:retry — pushes failed jobs back to their queue.
 */
final class QueueRetryCommand extends Command
{
    public string $signature = 'queue:retry ids*';
    public string $description = 'Retries failed jobs by id ("all" retries every failed job)';
    public array $help = ['ids' => 'Failed job ids, or "all"'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $driver = Queue::driver();
        $ids = (array) $this->argument('ids');
        if ($ids === ['all']) {
            $ids = array_column($driver->failed(), 'id');
        }

        $code = self::SUCCESS;
        foreach ($ids as $id) {
            if ($driver->retry((string) $id)) {
                $this->info("Job {$id} pushed back to its queue.");
            } else {
                $this->error("Failed job {$id} not found.");
                $code = self::FAILURE;
            }
        }
        return $code;
    }
}
