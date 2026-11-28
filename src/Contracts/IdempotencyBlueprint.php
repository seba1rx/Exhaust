<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

/**
 * Remembers which operation keys (e.g. "uber:<event id>") were already
 * processed, so redelivered webhooks or duplicated jobs are not run twice.
 */
interface IdempotencyBlueprint
{
    /**
     * Atomically marks a key as taken.
     *
     * @param string $key operation key
     * @param int $ttl seconds the key is remembered
     * @return bool true for the first caller, false when the key was already taken
     */
    public function claim(string $key, int $ttl): bool;

    /**
     * Frees a key so the operation can run again (e.g. it failed and the sender will retry).
     *
     * @param string $key
     * @return void the next claim() of this key succeeds
     */
    public function release(string $key): void;

    /**
     * Tells whether a key is currently taken.
     *
     * @param string $key
     * @return bool
     */
    public function has(string $key): bool;
}
