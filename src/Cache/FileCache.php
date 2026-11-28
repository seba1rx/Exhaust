<?php

declare(strict_types=1);

namespace Exhaust\Cache;

use Exhaust\Contracts\CacheBlueprint;

/**
 * Cache stored as one file per key, shared by every PHP process on the same
 * host (web requests, workers, scheduler). Writes take an exclusive flock so
 * add() and increment() are atomic across processes.
 *
 * For several hosts/containers use a shared store (implement CacheBlueprint
 * on top of Redis or the database).
 */
class FileCache implements CacheBlueprint
{
    /**
     * @param string $directory where cache files are written (created if missing)
     * @throws \RuntimeException when the directory can not be created or written
     */
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cache directory '{$directory}' can not be created");
        }
        if (!is_writable($directory)) {
            throw new \RuntimeException("Cache directory '{$directory}' is not writable by the PHP user");
        }
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->read($this->path($key));
        return $entry === null ? $default : $entry[1];
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        return $this->withLock($key, function ($handle) use ($value, $ttl): bool {
            $this->write($handle, [$this->expiry($ttl), $value]);
            return true;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function add(string $key, mixed $value, ?int $ttl = null): bool
    {
        return $this->withLock($key, function ($handle) use ($value, $ttl): bool {
            if ($this->decode(stream_get_contents($handle, -1, 0)) !== null) {
                return false;
            }
            $this->write($handle, [$this->expiry($ttl), $value]);
            return true;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        return $this->read($this->path($key)) !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        $path = $this->path($key);
        return is_file($path) && @unlink($path);
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        return $this->withLock($key, function ($handle) use ($by, $ttl): int {
            $entry = $this->decode(stream_get_contents($handle, -1, 0)) ?? [$this->expiry($ttl), 0];
            $entry[1] = (int) $entry[1] + $by;
            $this->write($handle, $entry);
            return $entry[1];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function ttl(string $key): ?int
    {
        $entry = $this->read($this->path($key));
        if ($entry === null || $entry[0] === null) {
            return null;
        }
        return max(0, $entry[0] - time());
    }

    /**
     * Returns the file path of a key.
     *
     * @param string $key
     * @return string
     */
    private function path(string $key): string
    {
        return rtrim($this->directory, '/') . '/' . hash('sha256', $key) . '.cache';
    }

    /**
     * Reads a non-expired entry without locking.
     *
     * @param string $path
     * @return array{0: int|null, 1: mixed}|null
     */
    private function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        return $contents === false ? null : $this->decode($contents);
    }

    /**
     * Unserializes an entry and drops it when expired.
     *
     * @param string|false $contents
     * @return array{0: int|null, 1: mixed}|null
     */
    private function decode(string|false $contents): ?array
    {
        if ($contents === false || $contents === '') {
            return null;
        }
        $entry = @unserialize($contents, ['allowed_classes' => true]);
        if (!is_array($entry) || !array_key_exists(1, $entry)) {
            return null;
        }
        if ($entry[0] !== null && $entry[0] <= time()) {
            return null;
        }
        return $entry;
    }

    /**
     * Truncates the locked file and writes an entry.
     *
     * @param resource $handle
     * @param array{0: int|null, 1: mixed} $entry
     * @return void replaces the file contents
     */
    private function write($handle, array $entry): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, serialize($entry));
        fflush($handle);
    }

    /**
     * Runs a callback while holding an exclusive lock on the key's file.
     *
     * @template T
     * @param string $key
     * @param \Closure(resource): T $callback
     * @return T
     * @throws \RuntimeException when the file can not be opened
     */
    private function withLock(string $key, \Closure $callback): mixed
    {
        $handle = @fopen($this->path($key), 'c+');
        if ($handle === false) {
            throw new \RuntimeException("Cache file for '{$key}' can not be opened in '{$this->directory}'");
        }
        try {
            flock($handle, LOCK_EX);
            return $callback($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Converts a TTL into an absolute expiry time.
     *
     * @param int|null $ttl seconds
     * @return int|null unix time, null for no expiry
     */
    private function expiry(?int $ttl): ?int
    {
        return ($ttl === null || $ttl <= 0) ? null : time() + $ttl;
    }
}
