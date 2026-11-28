<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Queue\Queue;

/**
 * queue:forget — deletes one failed job.
 */
final class QueueForgetCommand extends Command
{
    public string $signature = 'queue:forget id';
    public string $description = 'Deletes a failed job';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $id = (string) $this->argument('id');
        if (!Queue::driver()->forget($id)) {
            $this->error("Failed job {$id} not found.");
            return self::FAILURE;
        }
        $this->info("Failed job {$id} deleted.");
        return self::SUCCESS;
    }
}
