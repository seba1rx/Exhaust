<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Console\KernelAware;
use Exhaust\Console\UsesKernel;

/**
 * schedule:run — runs the scheduled tasks due this minute (call it every minute from cron).
 */
final class ScheduleRunCommand extends Command implements KernelAware
{
    use UsesKernel;

    public string $signature = 'schedule:run';
    public string $description = 'Runs the scheduled tasks that are due now';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $results = $this->kernel->buildSchedule()->runDue(new \DateTimeImmutable());
        if ($results === []) {
            $this->line('No scheduled tasks are due.');
            return self::SUCCESS;
        }

        $failed = false;
        foreach ($results as $name => $result) {
            $failed = $failed || str_starts_with($result, 'failed');
            $this->line(sprintf('[%s] %s: %s', date('Y-m-d H:i'), $name, $result));
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
