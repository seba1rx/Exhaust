<?php

declare(strict_types=1);

namespace Exhaust\Health;

/**
 * Outcome of a readiness check that had nothing to check (see Health::skipped()).
 */
final class SkippedCheck
{
    /**
     * @param string $reason shown as the check's message in /ready
     */
    public function __construct(public readonly string $reason = '')
    {
    }
}
