<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Queue\Queue;
use Exhaust\Queue\Worker;
use Exhaust\Queue\WorkerOptions;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * queue:work — runs the queue worker (meant to be kept alive by supervisord / the container).
 */
final class QueueWorkCommand extends Command
{
    public string $signature = 'queue:work [--queue=] [--sleep=] [--max-jobs=] [--max-time=] [--memory=] [--reserve-for=] [--stop-when-empty] [--fresh-connection]';
    public string $description = 'Processes queued jobs until stopped (SIGTERM finishes the current job first)';
    public array $help = [
        '--queue' => 'Comma-separated queues in priority order',
        '--sleep' => 'Seconds to wait when the queues are empty',
        '--max-jobs' => 'Stop after this many jobs (0 = no limit)',
        '--max-time' => 'Stop after this many seconds (0 = no limit)',
        '--memory' => 'Stop when memory reaches this many MB',
        '--reserve-for' => 'Seconds a job stays reserved; keep above the longest job timeout',
        '--stop-when-empty' => 'Exit as soon as the queues are empty',
        '--fresh-connection' => 'New database session for every job (row level security, SET variables)',
    ];
    public array $defaults = ['queue' => Queue::DEFAULT_QUEUE, 'sleep' => '1', 'max-jobs' => '0', 'max-time' => '0', 'memory' => '128', 'reserve-for' => '90'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $queues = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('queue')))));
        $options = new WorkerOptions(
            queues: $queues ?: [Queue::DEFAULT_QUEUE],
            sleep: (int) $this->option('sleep'),
            maxJobs: (int) $this->option('max-jobs'),
            maxTime: (int) $this->option('max-time'),
            memoryMb: (int) $this->option('memory'),
            stopWhenEmpty: (bool) $this->option('stop-when-empty'),
            reserveFor: (int) $this->option('reserve-for'),
            freshConnection: (bool) $this->option('fresh-connection'),
        );

        $logger = new ConsoleLogger($this->output, [
            LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::WARNING => OutputInterface::VERBOSITY_NORMAL,
        ]);

        $this->info('Worker started on: ' . implode(', ', $options->queues));
        return (new Worker(Queue::driver(), $logger))->run($options);
    }
}
