<?php

declare(strict_types=1);

namespace Exhaust\Queue;

/**
 * Base class for queued jobs.
 *
 *   final class ProcessUberOrder extends Job
 *   {
 *       public int $tries = 5;
 *       public ?string $queue = 'webhooks';
 *
 *       public function __construct(public readonly string $eventId, public readonly string $rawBody) {}
 *
 *       public function uniqueKey(): ?string { return 'uber:' . $this->eventId; }
 *
 *       public function handle(): void { ... }
 *   }
 *
 *   Queue::push(new ProcessUberOrder($id, $request->rawBody()));
 *
 * Jobs are serialized with serialize(): keep properties to scalars, arrays
 * and small value objects (store ids, not Eloquent models or connections).
 */
abstract class Job
{
    /**
     * Attempts before the job is moved to the failed jobs (DLQ)
     * @var int
     */
    public int $tries = 3;

    /**
     * Max seconds one attempt may run; the worker kills it after that (needs pcntl)
     * @var int
     */
    public int $timeout = 60;

    /**
     * Queue name to use when Queue::push() gets none
     * @var string|null
     */
    public ?string $queue = null;

    /**
     * Tenant that pushed the job; restored by the worker before handle()
     * @var int|string|null
     */
    public int|string|null $tenantId = null;

    /**
     * Runs the job.
     *
     * @return void throw to make the attempt fail (it is retried with backoff)
     * @throws \Throwable any error marks the attempt as failed
     */
    abstract public function handle(): void;

    /**
     * Seconds to wait before the next attempt. Exponential by default:
     * 10s, 20s, 40s, ... capped at one hour.
     *
     * @param int $attempt the attempt that just failed (1-based)
     * @return int delay in seconds
     */
    public function backoff(int $attempt): int
    {
        return (int) min(3600, 10 * (2 ** max(0, $attempt - 1)));
    }

    /**
     * Deduplication key: while a job with the same key is pending or running,
     * pushing another one is ignored. Typically the provider's event id.
     *
     * @return string|null null for no deduplication
     */
    public function uniqueKey(): ?string
    {
        return null;
    }

    /**
     * Called once when the job ran out of attempts and goes to the failed jobs.
     *
     * @param \Throwable $e the last error
     * @return void override to alert, compensate or log
     */
    public function failed(\Throwable $e): void
    {
    }
}
