<?php

declare(strict_types=1);

namespace Exhaust\Queue;

use Exhaust\Contracts\QueueBlueprint;
use Exhaust\Queue\Drivers\DatabaseQueue;
use Exhaust\Queue\Drivers\MemoryQueue;
use Exhaust\Tenancy\Tenant;

/**
 * Entry point to push jobs.
 *
 *   Queue::push(new ProcessUberOrder($eventId, $raw));        // queue from $job->queue or 'default'
 *   Queue::push(new SyncMenu($storeId), 'sync', delay: 300);
 *
 * The driver defaults to DatabaseQueue; swap it with Queue::use() at
 * bootstrap (e.g. a Redis/SQS implementation of QueueBlueprint), or use
 * Queue::fake() in tests.
 */
final class Queue
{
    /** Queue used when neither the call nor the job names one */
    public const DEFAULT_QUEUE = 'default';

    /**
     * The active driver
     * @var QueueBlueprint|null
     */
    private static ?QueueBlueprint $driver = null;

    /**
     * Sets the driver.
     *
     * @param QueueBlueprint|null $driver null to go back to the DatabaseQueue default
     * @return void every push/worker uses this driver from now on
     */
    public static function use(?QueueBlueprint $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * Returns the active driver.
     *
     * @return QueueBlueprint
     */
    public static function driver(): QueueBlueprint
    {
        return self::$driver ??= new DatabaseQueue();
    }

    /**
     * Replaces the driver with an in-memory one, for tests.
     *
     * @return MemoryQueue the fake, to inspect pushed jobs
     */
    public static function fake(): MemoryQueue
    {
        $fake = new MemoryQueue();
        self::$driver = $fake;
        return $fake;
    }

    /**
     * Serializes and pushes a job.
     *
     * The current tenant is stored in the job so the worker can restore it.
     *
     * @param Job $job
     * @param string|null $queue overrides $job->queue
     * @param int $delay seconds before the job becomes available
     * @return string|null job id, or null when skipped as a duplicate (same uniqueKey pending)
     */
    public static function push(Job $job, ?string $queue = null, int $delay = 0): ?string
    {
        $queue ??= $job->queue ?? self::DEFAULT_QUEUE;
        $job->tenantId ??= Tenant::id();

        return self::driver()->push($queue, self::payload($job), $delay, $job->uniqueKey());
    }

    /**
     * Builds the JSON envelope of a job.
     *
     * The envelope keeps tries/timeout readable without unserializing, so a job
     * whose class no longer exists can still be failed properly.
     *
     * @param Job $job
     * @return string
     */
    public static function payload(Job $job): string
    {
        return (string) json_encode([
            'class' => $job::class,
            'job' => base64_encode(serialize($job)),
            'tries' => $job->tries,
            'timeout' => $job->timeout,
            'unique_key' => $job->uniqueKey(),
            'pushed_at' => time(),
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Rebuilds the job object from a payload.
     *
     * @param string $payload
     * @return Job
     * @throws \UnexpectedValueException when the payload is corrupt or the class is gone
     */
    public static function unserialize(string $payload): Job
    {
        $envelope = json_decode($payload, true);
        $class = is_array($envelope) ? ($envelope['class'] ?? null) : null;
        if (!is_string($class) || !is_string($envelope['job'] ?? null)) {
            throw new \UnexpectedValueException('Corrupt job payload');
        }
        if (!class_exists($class) || !is_subclass_of($class, Job::class)) {
            throw new \UnexpectedValueException("Job class '{$class}' does not exist");
        }

        $job = unserialize((string) base64_decode($envelope['job'], true), ['allowed_classes' => true]);
        if (!$job instanceof Job) {
            throw new \UnexpectedValueException("Payload of '{$class}' can not be unserialized");
        }
        return $job;
    }

    /**
     * Returns the jobs a fake queue received, unserialized, optionally filtered by class.
     *
     * @param class-string<Job>|null $class
     * @param string|null $queue
     * @return array<int, Job>
     * @throws \LogicException when the driver is not a MemoryQueue (call Queue::fake() first)
     */
    public static function pushed(?string $class = null, ?string $queue = null): array
    {
        $driver = self::driver();
        if (!$driver instanceof MemoryQueue) {
            throw new \LogicException('Queue::pushed() needs Queue::fake()');
        }

        $jobs = [];
        foreach ($driver->jobs($queue) as $record) {
            $job = self::unserialize($record['payload']);
            if ($class === null || $job instanceof $class) {
                $jobs[] = $job;
            }
        }
        return $jobs;
    }
}
