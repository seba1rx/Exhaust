<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Console\KernelAware;
use Exhaust\Console\UsesKernel;

/**
 * schedule:work — runs the scheduler every minute in the foreground (container entrypoint, no cron needed).
 */
final class ScheduleWorkCommand extends Command implements KernelAware
{
    use UsesKernel;

    public string $signature = 'schedule:work';
    public string $description = 'Runs the scheduler every minute until stopped (SIGTERM-safe)';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $stop = false;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function () use (&$stop): void {
                    $stop = true;
                });
            }
        }

        $this->info('Scheduler started.');
        while (!$stop) {
            // wake up at the start of the next minute
            $sleepUntil = (intdiv(time(), 60) + 1) * 60;
            while (!$stop && time() < $sleepUntil) {
                usleep(200_000);
            }
            if ($stop) {
                break;
            }
            foreach ($this->kernel->buildSchedule()->runDue(new \DateTimeImmutable()) as $name => $result) {
                $this->line(sprintf('[%s] %s: %s', date('Y-m-d H:i'), $name, $result));
            }
        }
        return self::SUCCESS;
    }
}
