<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Console\KernelAware;
use Exhaust\Console\UsesKernel;
use Exhaust\Scheduling\Event;

/**
 * schedule:list — prints the scheduled tasks.
 */
final class ScheduleListCommand extends Command implements KernelAware
{
    use UsesKernel;

    public string $signature = 'schedule:list';
    public string $description = 'Lists the scheduled tasks';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $now = new \DateTimeImmutable();
        $rows = array_map(static fn (Event $e): array => [
            $e->getExpression(),
            $e->getName(),
            $e->allowsOverlapping() ? 'yes' : 'no',
            $e->isDue($now) ? 'yes' : '',
        ], $this->kernel->buildSchedule()->events());

        if ($rows === []) {
            $this->info('No scheduled tasks.');
            return self::SUCCESS;
        }
        $this->table(['Cron', 'Task', 'Overlap', 'Due now'], $rows);
        return self::SUCCESS;
    }
}
