<?php

declare(strict_types=1);

namespace Exhaust\Queue;

/**
 * Settings of a worker run (mirrors the queue:work options).
 */
final class WorkerOptions
{
    /**
     * @param array<int, string> $queues queues to read, in priority order
     * @param int $sleep seconds to wait when every queue is empty
     * @param int $maxJobs stop after this many jobs (0 = no limit)
     * @param int $maxTime stop after this many seconds (0 = no limit)
     * @param int $memoryMb stop when memory usage reaches this many MB
     * @param bool $stopWhenEmpty stop as soon as every queue is empty
     * @param int $reserveFor seconds a reservation lasts; keep it above the longest job timeout
     * @param bool $freshConnection renew the database connections after each job, so session settings do not
     *                              reach the next one (persistent PDO connections are not reset)
     */
    public function __construct(
        public readonly array $queues = [Queue::DEFAULT_QUEUE],
        public readonly int $sleep = 1,
        public readonly int $maxJobs = 0,
        public readonly int $maxTime = 0,
        public readonly int $memoryMb = 128,
        public readonly bool $stopWhenEmpty = false,
        public readonly int $reserveFor = 90,
        public readonly bool $freshConnection = false,
    ) {
    }
}
