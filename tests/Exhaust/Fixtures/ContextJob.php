<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

use Exhaust\Logging\LogContext;
use Exhaust\Queue\Job;

/** Adds a field to the log context and optionally fails with a database error */
final class ContextJob extends Job
{
    public int $tries = 1;

    public function __construct(private readonly bool $fail = false)
    {
    }

    public function handle(): void
    {
        LogContext::set('from_job', 'x');
        if ($this->fail) {
            throw new \PDOException("SQLSTATE[23000]: Duplicate entry 's3cr3t' for key 'users.email'");
        }
    }
}
