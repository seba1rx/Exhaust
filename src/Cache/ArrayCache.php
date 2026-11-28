<?php

declare(strict_types=1);

namespace Exhaust\Cache;

use Exhaust\Contracts\CacheBlueprint;

/**
 * In-process cache. Lives only for the current request/process: use it in
 * tests or for values that must not be shared between workers.
 */
class ArrayCache implements CacheBlueprint
{
    /**
     * Stored entries: key => [expiresAt|null, value]
     * @var array<string, array{0: int|null, 1: mixed}>
     */
    private array $items = [];

    /**
     * Clock used to compute expiry, injectable for tests
     * @var \Closure(): int
     */
    private \Closure $clock;

    /**
     * @param \Closure|null $clock returns the current unix time; defaults to time()
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->has($key) ? $this->items[$key][1] : $default;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $this->items[$key] = [$this->expiry($ttl), $value];
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function add(string $key, mixed $value, ?int $ttl = null): bool
    {
        if ($this->has($key)) {
            return false;
        }
        return $this->set($key, $value, $ttl);
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        if (!isset($this->items[$key])) {
            return false;
        }
        $expires = $this->items[$key][0];
        if ($expires !== null && $expires <= ($this->clock)()) {
            unset($this->items[$key]);
            return false;
        }
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        $existed = isset($this->items[$key]);
        unset($this->items[$key]);
        return $existed;
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        if (!$this->has($key)) {
            $this->items[$key] = [$this->expiry($ttl), 0];
        }
        $this->items[$key][1] = (int) $this->items[$key][1] + $by;
        return $this->items[$key][1];
    }

    /**
     * {@inheritDoc}
     */
    public function ttl(string $key): ?int
    {
        if (!$this->has($key) || $this->items[$key][0] === null) {
            return null;
        }
        return max(0, $this->items[$key][0] - ($this->clock)());
    }

    /**
     * Converts a TTL into an absolute expiry time.
     *
     * @param int|null $ttl seconds
     * @return int|null unix time, null for no expiry
     */
    private function expiry(?int $ttl): ?int
    {
        return ($ttl === null || $ttl <= 0) ? null : ($this->clock)() + $ttl;
    }
}
