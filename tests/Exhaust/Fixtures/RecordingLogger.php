<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

use Psr\Log\AbstractLogger;

/**
 * PSR-3 logger that keeps the records in memory (plug it with Log::extend()).
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{0: mixed, 1: string, 2: array<string, mixed>}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param \Stringable|string $message
     * @param array<string, mixed> $context
     * @return void the record is stored
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
