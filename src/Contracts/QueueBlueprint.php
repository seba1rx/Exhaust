<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

use Exhaust\Queue\QueuedJob;

/**
 * Storage driver for queued jobs (database, memory, redis, sqs...).
 *
 * The driver only moves opaque payloads around; serialization, retries and
 * backoff are handled by Queue and Worker.
 */
interface QueueBlueprint
{
    /**
     * Adds a payload to a queue.
     *
     * @param string $queue queue name
     * @param string $payload opaque payload
     * @param int $delay seconds before it becomes available
     * @param string|null $uniqueKey dedup key: ignored while another pending/running job has it
     * @return string|null the job id, or null when skipped as a duplicate
     */
    public function push(string $queue, string $payload, int $delay = 0, ?string $uniqueKey = null): ?string;

    /**
     * Reserves the next available job, incrementing its attempts.
     *
     * Jobs reserved longer than $reserveFor seconds (a crashed worker) become
     * available again.
     *
     * @param string $queue
     * @param int $reserveFor seconds the reservation lasts
     * @return QueuedJob|null null when the queue is empty
     */
    public function pop(string $queue, int $reserveFor = 90): ?QueuedJob;

    /**
     * Removes a finished job.
     *
     * @param QueuedJob $job
     * @return void the job no longer exists in the queue
     */
    public function delete(QueuedJob $job): void;

    /**
     * Puts a reserved job back to be retried later.
     *
     * @param QueuedJob $job
     * @param int $delay seconds before it becomes available again
     * @return void the job is pending again
     */
    public function release(QueuedJob $job, int $delay = 0): void;

    /**
     * Moves a job to the failed jobs (dead letter queue).
     *
     * @param QueuedJob $job
     * @param \Throwable $e the last error
     * @return void the job leaves its queue and is stored as failed
     */
    public function fail(QueuedJob $job, \Throwable $e): void;

    /**
     * Counts pending + reserved jobs of a queue.
     *
     * @param string $queue
     * @return int
     */
    public function size(string $queue): int;

    /**
     * Lists failed jobs, newest first.
     *
     * @return array<int, array{id: string, queue: string, payload: string, exception: string, failed_at: int}>
     */
    public function failed(): array;

    /**
     * Pushes a failed job back to its queue and removes it from the failed jobs.
     *
     * @param string $failedId id from failed()
     * @return bool false when the id does not exist
     */
    public function retry(string $failedId): bool;

    /**
     * Deletes one failed job.
     *
     * @param string $failedId
     * @return bool false when the id does not exist
     */
    public function forget(string $failedId): bool;

    /**
     * Deletes all failed jobs.
     *
     * @return int how many were deleted
     */
    public function flushFailed(): int;
}
