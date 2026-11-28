<?php

declare(strict_types=1);

namespace Exhaust\Queue;

/**
 * A job record reserved from a queue driver.
 */
final class QueuedJob
{
    /**
     * @param string $id driver id of the record
     * @param string $queue queue it came from
     * @param string $payload JSON payload written by Queue::push()
     * @param int $attempts attempts including the current one
     */
    public function __construct(
        public readonly string $id,
        public readonly string $queue,
        public readonly string $payload,
        public readonly int $attempts,
    ) {
    }

    /**
     * Decodes the payload envelope.
     *
     * @return array{class?: string, job?: string, tries?: int, timeout?: int, unique_key?: string|null, pushed_at?: int}
     */
    public function envelope(): array
    {
        $data = json_decode($this->payload, true);
        return is_array($data) ? $data : [];
    }
}
