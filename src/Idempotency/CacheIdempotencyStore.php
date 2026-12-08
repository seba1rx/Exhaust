<?php

declare(strict_types=1);

namespace Exhaust\Idempotency;

use Exhaust\Contracts\CacheBlueprint;
use Exhaust\Contracts\ReplayableIdempotencyBlueprint;

/**
 * Idempotency keys kept in a cache store (atomic add()).
 *
 * Fine for one host; with several containers use DatabaseIdempotencyStore or
 * a shared cache, otherwise each host keeps its own keys.
 */
class CacheIdempotencyStore implements ReplayableIdempotencyBlueprint
{
    /**
     * @param CacheBlueprint $cache
     * @param string $prefix prefix of the cache keys
     */
    public function __construct(private readonly CacheBlueprint $cache, private readonly string $prefix = 'idempotency:')
    {
    }

    /**
     * {@inheritDoc}
     */
    public function claim(string $key, int $ttl): bool
    {
        return $this->cache->add($this->prefix . $key, time(), $ttl);
    }

    /**
     * {@inheritDoc}
     */
    public function remember(string $key, array $record, int $ttl): void
    {
        $this->cache->set($this->prefix . $key, $record, $ttl);
    }

    /**
     * {@inheritDoc}
     */
    public function recall(string $key): ?array
    {
        $record = $this->cache->get($this->prefix . $key);
        return is_array($record) ? $record : null;
    }

    /**
     * {@inheritDoc}
     */
    public function release(string $key): void
    {
        $this->cache->delete($this->prefix . $key);
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        return $this->cache->has($this->prefix . $key);
    }
}
