<?php

declare(strict_types=1);

namespace Exhaust\Support;

/**
 * What a program run with Process::run() left.
 */
final readonly class ProcessResult
{
    /**
     * @param int $exitCode exit status, -1 when it was killed
     * @param string $stdout
     * @param string $stderr
     * @param bool $timedOut it was killed for exceeding the time limit
     * @param bool $truncated it was killed for exceeding the output limit; the output is cut
     */
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $timedOut = false,
        public bool $truncated = false,
    ) {
    }

    /**
     * Tells whether the program ended by itself with exit status 0.
     *
     * @return bool
     */
    public function ok(): bool
    {
        return $this->exitCode === 0 && !$this->timedOut && !$this->truncated;
    }
}
