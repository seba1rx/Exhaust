<?php

declare(strict_types=1);

namespace Exhaust\Queue\Drivers;

use Exhaust\Contracts\QueueBlueprint;
use Exhaust\Queue\QueuedJob;

/**
 * In-process queue for tests (Queue::fake()) and "sync"-style local runs.
 * Nothing is persisted: jobs are lost when the process ends.
 */
class MemoryQueue implements QueueBlueprint
{
    /**
     * Jobs by id: [queue, payload, attempts, availableAt, reservedUntil|null, uniqueKey|null]
     * @var array<string, array{queue: string, payload: string, attempts: int, available_at: int, reserved_until: int|null, unique_key: string|null}>
     */
    private array $jobs = [];

    /**
     * Failed jobs by id
     * @var array<string, array{id: string, queue: string, payload: string, exception: string, failed_at: int}>
     */
    private array $failedJobs = [];

    /**
     * Next numeric id
     * @var int
     */
    private int $nextId = 1;

    /**
     * Clock returning the current unix time
     * @var \Closure(): int
     */
    private \Closure $clock;

    /**
     * @param \Closure|null $clock returns the current unix time; defaults to time()
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * {@inheritDoc}
     */
    public function push(string $queue, string $payload, int $delay = 0, ?string $uniqueKey = null): ?string
    {
        if ($uniqueKey !== null) {
            foreach ($this->jobs as $job) {
                if ($job['unique_key'] === $uniqueKey) {
                    return null;
                }
            }
        }

        $id = (string) $this->nextId++;
        $this->jobs[$id] = [
            'queue' => $queue,
            'payload' => $payload,
            'attempts' => 0,
            'available_at' => ($this->clock)() + max(0, $delay),
            'reserved_until' => null,
            'unique_key' => $uniqueKey,
        ];
        return $id;
    }

    /**
     * {@inheritDoc}
     */
    public function pop(string $queue, int $reserveFor = 90): ?QueuedJob
    {
        $now = ($this->clock)();
        foreach ($this->jobs as $id => $job) {
            if ($job['queue'] !== $queue) {
                continue;
            }
            $free = $job['reserved_until'] === null || $job['reserved_until'] <= $now;
            if ($free && $job['available_at'] <= $now) {
                $this->jobs[$id]['attempts']++;
                $this->jobs[$id]['reserved_until'] = $now + $reserveFor;
                return new QueuedJob((string) $id, $queue, $job['payload'], $this->jobs[$id]['attempts']);
            }
        }
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(QueuedJob $job): void
    {
        unset($this->jobs[$job->id]);
    }

    /**
     * {@inheritDoc}
     */
    public function release(QueuedJob $job, int $delay = 0): void
    {
        if (isset($this->jobs[$job->id])) {
            $this->jobs[$job->id]['reserved_until'] = null;
            $this->jobs[$job->id]['available_at'] = ($this->clock)() + max(0, $delay);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function fail(QueuedJob $job, \Throwable $e): void
    {
        unset($this->jobs[$job->id]);
        $id = 'f' . $this->nextId++;
        $this->failedJobs[$id] = [
            'id' => $id,
            'queue' => $job->queue,
            'payload' => $job->payload,
            'exception' => $e::class . ': ' . $e->getMessage(),
            'failed_at' => ($this->clock)(),
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function size(string $queue): int
    {
        return count(array_filter($this->jobs, static fn (array $j): bool => $j['queue'] === $queue));
    }

    /**
     * {@inheritDoc}
     */
    public function failed(): array
    {
        return array_values(array_reverse($this->failedJobs));
    }

    /**
     * {@inheritDoc}
     */
    public function retry(string $failedId): bool
    {
        if (!isset($this->failedJobs[$failedId])) {
            return false;
        }
        $failed = $this->failedJobs[$failedId];
        unset($this->failedJobs[$failedId]);
        $this->push($failed['queue'], $failed['payload']);
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function forget(string $failedId): bool
    {
        $existed = isset($this->failedJobs[$failedId]);
        unset($this->failedJobs[$failedId]);
        return $existed;
    }

    /**
     * {@inheritDoc}
     */
    public function flushFailed(): int
    {
        $count = count($this->failedJobs);
        $this->failedJobs = [];
        return $count;
    }

    /**
     * Returns every pending/reserved payload of a queue (or all queues), for test assertions.
     *
     * @param string|null $queue
     * @return array<int, array{id: string, queue: string, payload: string, attempts: int}>
     */
    public function jobs(?string $queue = null): array
    {
        $out = [];
        foreach ($this->jobs as $id => $job) {
            if ($queue === null || $job['queue'] === $queue) {
                $out[] = ['id' => (string) $id, 'queue' => $job['queue'], 'payload' => $job['payload'], 'attempts' => $job['attempts']];
            }
        }
        return $out;
    }
}
