<?php

declare(strict_types=1);

namespace Exhaust\Queue;

use Exhaust\Contracts\QueueBlueprint;
use Exhaust\Exceptions\SafeMessage;
use Exhaust\Logging\LogContext;
use Exhaust\Tenancy\Tenant;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Long-running process that takes jobs from the queue and runs them.
 *
 * - A failing job is released with the job's backoff() until it runs out of
 *   $tries; then it goes to the failed jobs (DLQ) and Job::failed() is called.
 * - A transaction a job leaves open is rolled back and the attempt fails. With
 *   WorkerOptions::$freshConnection every job also starts on a new database session.
 * - SIGTERM / SIGINT / SIGQUIT: the current job finishes, then the worker exits
 *   (safe for docker stop / supervisord). Needs the pcntl extension.
 * - Job::$timeout: the attempt is killed with SIGALRM and the process exits
 *   with code 1, so the supervisor restarts a clean worker. The job becomes
 *   available again when its reservation expires.
 */
class Worker
{
    /** Exit code used when a job exceeded its timeout */
    public const EXIT_TIMEOUT = 1;

    /**
     * Set by signal handlers or stop()
     * @var bool
     */
    private bool $shouldQuit = false;

    /** @var bool close the database connections after each job (set by run()) */
    private bool $freshConnection = false;

    /**
     * @param QueueBlueprint $driver
     * @param LoggerInterface $logger receives one line per processed/failed job
     */
    public function __construct(
        private readonly QueueBlueprint $driver,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Runs jobs until a stop condition is met.
     *
     * @param WorkerOptions $options
     * @return int exit code (0 = stopped normally)
     */
    public function run(WorkerOptions $options): int
    {
        $this->listenForSignals();
        $this->freshConnection = $options->freshConnection;
        $started = time();
        $processed = 0;

        while (!$this->shouldQuit) {
            $didWork = $this->runNextJob($options->queues, $options->reserveFor);

            if ($didWork) {
                $processed++;
            } elseif ($options->stopWhenEmpty) {
                break;
            } else {
                $this->sleep($options->sleep);
            }

            if ($options->maxJobs > 0 && $processed >= $options->maxJobs) {
                break;
            }
            if ($options->maxTime > 0 && time() - $started >= $options->maxTime) {
                break;
            }
            if (memory_get_usage(true) / 1048576 >= $options->memoryMb) {
                $this->logger->warning('Worker memory limit reached, stopping', ['memory_mb' => $options->memoryMb]);
                break;
            }
        }

        return 0;
    }

    /**
     * Reserves and processes the next job of the first non-empty queue.
     *
     * @param array<int, string> $queues in priority order
     * @param int $reserveFor reservation length in seconds
     * @return bool true when a job was processed
     */
    public function runNextJob(array $queues, int $reserveFor = 90): bool
    {
        foreach ($queues as $queue) {
            $job = $this->driver->pop($queue, $reserveFor);
            if ($job !== null) {
                $this->process($job);
                return true;
            }
        }
        return false;
    }

    /**
     * Runs one reserved job and deletes, releases or fails it.
     *
     * @param QueuedJob $record
     * @return void the record is deleted (success), released (retry) or failed (DLQ)
     */
    public function process(QueuedJob $record): void
    {
        // the worker is a long process: what one job adds to the log context must not reach the next
        $context = LogContext::fields();
        try {
            $this->processRecord($record);
        } finally {
            LogContext::replace($context);
        }
    }

    /**
     * Runs one popped job and settles its record: deleted, released or failed.
     *
     * @param QueuedJob $record
     * @return void the record leaves the reserved state
     */
    private function processRecord(QueuedJob $record): void
    {
        $envelope = $record->envelope();
        $tries = max(1, (int) ($envelope['tries'] ?? 1));
        $context = ['job' => $envelope['class'] ?? '?', 'id' => $record->id, 'queue' => $record->queue, 'attempt' => $record->attempts];

        // a worker killed mid-job (timeout, OOM) leaves attempts incremented without a result
        if ($record->attempts > $tries) {
            $this->failRecord($record, null, new \RuntimeException("Job exceeded its {$tries} attempts (probably timed out or crashed the worker)"), $context);
            return;
        }

        try {
            $job = Queue::unserialize($record->payload);
        } catch (\Throwable $e) {
            $this->failRecord($record, null, $e, $context);
            return;
        }

        if ($job->tenantId !== null) {
            $context['tenant'] = $job->tenantId;
        }

        $start = microtime(true);
        $database = new DatabaseState();
        $e = null;
        try {
            $this->withTimeout($job->timeout, $context, fn () => Tenant::run($job->tenantId, fn () => $job->handle()));
        } catch (\Throwable $thrown) {
            $e = $thrown;
        }
        // before the queue writes anything: inside the job's transaction it would never be committed
        if ($this->cleanDatabase($database) && $e === null) {
            $e = new \RuntimeException('The job returned with an open database transaction; it was rolled back');
        }

        if ($e !== null) {
            if ($record->attempts >= $tries) {
                $this->failRecord($record, $job, $e, $context);
                return;
            }
            $delay = $job->backoff($record->attempts);
            $this->driver->release($record, $delay);
            $this->logger->warning('Job failed, will retry', $context + ['delay' => $delay, 'error' => SafeMessage::message($e)]);
            return;
        }

        $this->driver->delete($record);
        $this->logger->info('Job processed', $context + ['ms' => round((microtime(true) - $start) * 1000, 1)]);
    }

    /**
     * Asks the worker to stop after the current job.
     *
     * @return void run() returns at the next loop iteration
     */
    public function stop(): void
    {
        $this->shouldQuit = true;
    }

    /**
     * Moves a record to the failed jobs and calls the job's failed() hook.
     *
     * @param QueuedJob $record
     * @param Job|null $job null when it could not be unserialized
     * @param \Throwable $e
     * @param array<string, mixed> $context
     * @return void the record is stored as failed
     */
    private function failRecord(QueuedJob $record, ?Job $job, \Throwable $e, array $context): void
    {
        $this->driver->fail($record, $e);
        $this->logger->error('Job moved to failed jobs', $context + ['error' => SafeMessage::message($e)]);

        if ($job !== null) {
            $database = new DatabaseState();
            try {
                Tenant::run($job->tenantId, fn () => $job->failed($e));
            } catch (\Throwable $hookError) {
                $this->logger->error('Job failed() hook threw', $context + ['error' => SafeMessage::message($hookError)]);
            }
            if ($this->cleanDatabase($database)) {
                $this->logger->error('Job failed() hook left a database transaction open; rolled back', $context);
            }
        }
    }

    /**
     * Undoes what a job or its hook left in the database connections.
     *
     * @param DatabaseState $database taken before running it
     * @return bool true when a transaction had to be rolled back
     */
    private function cleanDatabase(DatabaseState $database): bool
    {
        $leaked = $database->rollBack();
        if ($this->freshConnection) {
            $database->reconnect();
        }
        if ($leaked || $this->freshConnection) {
            // a rollback also reverts what a listener wrote in the session (set_config in PostgreSQL),
            // and a new session has nothing of it: it could keep, or lack, the tenant of this job
            try {
                Tenant::resync();
            } catch (\Throwable $e) {
                $database->reconnect();
                $this->logger->error('A tenant listener threw while restoring the database session', ['error' => SafeMessage::message($e)]);
            }
        }
        return $leaked;
    }

    /**
     * Runs a callback with an alarm that kills the process after $seconds.
     *
     * @param int $seconds 0 = no timeout
     * @param array<string, mixed> $context for the log line
     * @param \Closure(): mixed $callback
     * @return void the callback ran to completion (or threw)
     */
    private function withTimeout(int $seconds, array $context, \Closure $callback): void
    {
        $canAlarm = $seconds > 0 && function_exists('pcntl_alarm') && function_exists('pcntl_signal');
        if ($canAlarm) {
            pcntl_signal(SIGALRM, function () use ($context, $seconds): void {
                $this->logger->error("Job timed out after {$seconds}s, killing worker", $context);
                exit(self::EXIT_TIMEOUT);
            });
            pcntl_alarm($seconds);
        }

        try {
            $callback();
        } finally {
            if ($canAlarm) {
                pcntl_alarm(0);
            }
        }
    }

    /**
     * Installs the graceful-stop signal handlers.
     *
     * @return void SIGTERM/SIGINT/SIGQUIT set the quit flag (when pcntl is available)
     */
    private function listenForSignals(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, function () use ($signal): void {
                $this->logger->info('Signal received, stopping after the current job', ['signal' => $signal]);
                $this->shouldQuit = true;
            });
        }
    }

    /**
     * Sleeps without delaying a stop signal for long.
     *
     * @param int $seconds
     * @return void returns after $seconds or as soon as a stop was requested
     */
    private function sleep(int $seconds): void
    {
        $until = microtime(true) + max(0, $seconds);
        while (!$this->shouldQuit && microtime(true) < $until) {
            usleep(100_000);
        }
    }
}
