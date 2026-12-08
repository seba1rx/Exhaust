<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

/**
 * An idempotency store that also keeps what happened under a key, so IdempotentReplay can answer a
 * retry with the original response.
 */
interface ReplayableIdempotencyBlueprint extends IdempotencyBlueprint
{
    /**
     * Attaches data to a claimed key and renews how long it is remembered.
     *
     * @param string $key a key already taken with claim()
     * @param array<string, mixed> $record JSON-serialisable data
     * @param int $ttl seconds from now
     * @return void recall() returns the record
     */
    public function remember(string $key, array $record, int $ttl): void;

    /**
     * Returns the data attached to a key.
     *
     * @param string $key
     * @return array<string, mixed>|null null when the key is free or has no data yet
     */
    public function recall(string $key): ?array;
}
