<?php

declare(strict_types=1);

namespace Exhaust\Cache;

use Exhaust\Contracts\CacheBlueprint;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Cache in an SQL table, shared by every host that uses the database. add() and
 * increment() are atomic, so limits (LoginThrottle, RateLimit) hold across hosts.
 *
 * Create the table with DatabaseCache::createTable() and call prune()
 * periodically (e.g. from the scheduler) to drop expired rows.
 *
 * Do not use it inside a transaction that may roll back: the counts would be lost with it.
 */
class DatabaseCache implements CacheBlueprint
{
    /**
     * Clock used to compute expiry, injectable for tests
     * @var \Closure(): int
     */
    private \Closure $clock;

    /**
     * @param ConnectionInterface|null $connection defaults to the Capsule default connection
     * @param string $table
     * @param \Closure|null $clock returns the current unix time; defaults to time()
     */
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
        private readonly string $table = 'cache_entries',
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Creates the cache table when missing.
     *
     * @param SchemaBuilder $schema
     * @param string $table
     * @return void the table exists afterwards
     */
    public static function createTable(SchemaBuilder $schema, string $table = 'cache_entries'): void
    {
        if ($schema->hasTable($table)) {
            return;
        }
        $schema->create($table, function (Blueprint $t): void {
            // sha256 of the key: any length, and case-sensitive whatever the collation
            $t->char('cache_key', 64)->primary();
            // integers live in `number` so the database can add to them; anything else is serialized
            $t->bigInteger('number')->nullable();
            $t->longText('payload')->nullable();
            $t->unsignedInteger('expires_at')->nullable()->index();
        });
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $row = $this->find($key);
        if ($row === null) {
            return $default;
        }
        return $row->payload === null
            ? (int) $row->number
            : unserialize((string) base64_decode($row->payload), ['allowed_classes' => true]);
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $this->db()->table($this->table)->upsert(
            [$this->row($key, $value, $ttl)],
            ['cache_key'],
            ['number', 'payload', 'expires_at'],
        );
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function add(string $key, mixed $value, ?int $ttl = null): bool
    {
        $this->db()->table($this->table)
            ->where('cache_key', hash('sha256', $key))
            ->where('expires_at', '<=', ($this->clock)())
            ->delete();

        try {
            $this->db()->table($this->table)->insert($this->row($key, $value, $ttl));
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        return $this->find($key) !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        return $this->db()->table($this->table)->where('cache_key', hash('sha256', $key))->delete() > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        $db = $this->db();
        $now = ($this->clock)();
        $expires = $this->expiry($ttl);
        $grammar = $db->getQueryGrammar();
        $number = $grammar->wrap($this->table . '.number');
        $expiresAt = $grammar->wrap($this->table . '.expires_at');
        $expired = "{$expiresAt} IS NOT NULL AND {$expiresAt} <= {$now}";

        // the upsert locks the row until commit, so the value read back is this call's own
        return $db->transaction(function () use ($db, $key, $by, $expires, $number, $expiresAt, $expired): int {
            $db->table($this->table)->upsert(
                [['cache_key' => hash('sha256', $key), 'number' => $by, 'payload' => null, 'expires_at' => $expires]],
                ['cache_key'],
                [
                    // expires_at goes last: MySQL evaluates the assignments in order
                    'number' => new Expression("CASE WHEN {$expired} THEN {$by} ELSE COALESCE({$number}, 0) + {$by} END"),
                    'payload' => null,
                    'expires_at' => new Expression("CASE WHEN {$expired} THEN " . ($expires ?? 'NULL') . " ELSE {$expiresAt} END"),
                ],
            );
            return (int) $db->table($this->table)->where('cache_key', hash('sha256', $key))->value('number');
        }, 5);
    }

    /**
     * {@inheritDoc}
     */
    public function ttl(string $key): ?int
    {
        $row = $this->find($key);
        if ($row === null || $row->expires_at === null) {
            return null;
        }
        return max(0, (int) $row->expires_at - ($this->clock)());
    }

    /**
     * Deletes expired rows.
     *
     * @return int how many rows were deleted
     */
    public function prune(): int
    {
        return $this->db()->table($this->table)->where('expires_at', '<=', ($this->clock)())->delete();
    }

    /**
     * Returns the row of a key that has not expired.
     *
     * @param string $key
     * @return object|null
     */
    private function find(string $key): ?object
    {
        $row = $this->db()->table($this->table)->where('cache_key', hash('sha256', $key))->first();
        if ($row === null || ($row->expires_at !== null && (int) $row->expires_at <= ($this->clock)())) {
            return null;
        }
        return $row;
    }

    /**
     * Builds the row that stores a value.
     *
     * @param string $key
     * @param mixed $value
     * @param int|null $ttl
     * @return array<string, mixed>
     */
    private function row(string $key, mixed $value, ?int $ttl): array
    {
        return [
            'cache_key' => hash('sha256', $key),
            'number' => is_int($value) ? $value : null,
            'payload' => is_int($value) ? null : base64_encode(serialize($value)),
            'expires_at' => $this->expiry($ttl),
        ];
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

    /**
     * Returns the connection to use.
     *
     * @return ConnectionInterface
     */
    private function db(): ConnectionInterface
    {
        return $this->connection ?? Capsule::connection();
    }
}
