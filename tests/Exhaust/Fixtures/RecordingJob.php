<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

use Exhaust\Queue\Job;
use Exhaust\Tenancy\Tenant;

/**
 * Job used by the queue, scheduler and console tests: logs each run and can fail N times.
 */
final class RecordingJob extends Job
{
    /** @var array<int, string> */
    public static array $log = [];

    public function __construct(public string $name, public int $failTimes = 0, public ?string $key = null)
    {
    }

    public function handle(): void
    {
        self::$log[] = $this->name . '@' . (Tenant::id() ?? 'none');
        // the job is unserialized fresh on every attempt, so attempts are counted statically
        self::$attempts[$this->name] = (self::$attempts[$this->name] ?? 0) + 1;
        if (self::$attempts[$this->name] <= $this->failTimes) {
            throw new \RuntimeException('boom');
        }
        if ($this->name === 'always-fails') {
            throw new \RuntimeException('nope');
        }
    }

    /** @var array<string, int> */
    public static array $attempts = [];

    /** @var array<int, string> */
    public static array $failedCalls = [];

    public function uniqueKey(): ?string
    {
        return $this->key;
    }

    public function failed(\Throwable $e): void
    {
        self::$failedCalls[] = $this->name . ':' . $e->getMessage();
    }
}
