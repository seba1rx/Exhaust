<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

use Exhaust\Queue\Job;
use Illuminate\Database\Capsule\Manager as Capsule;

/** Job that leaves (or reads) database session state; `$mode` picks what it does. */
final class DbStateJob extends Job
{
    public int $tries = 2;

    /** @var list<mixed> what the "read" jobs and failed() saw */
    public static array $seen = [];

    public function __construct(public readonly string $mode)
    {
    }

    public function handle(): void
    {
        $db = Capsule::connection('worker_state');
        match ($this->mode) {
            'throw' => $this->write(fn () => $db->beginTransaction(), true),
            'hook' => throw new \RuntimeException('failed, and failed() will leak'),
            'return' => $this->write(fn () => $db->beginTransaction(), false),
            'raw' => $this->write(fn () => $db->unprepared('START TRANSACTION'), false),
            'nothing' => null,
            'pdo' => self::$seen[] = $db->getPdo()->query('SELECT @leftover')->fetchColumn(),
            'variable' => $db->statement("SET @leftover = 'from another job'"),
            'read' => self::$seen[] = $db->selectOne('SELECT @leftover AS v')->v,
        };
    }

    public function failed(\Throwable $e): void
    {
        if ($this->mode === 'hook') {
            $this->write(fn () => Capsule::connection('worker_state')->beginTransaction(), false);
        }
        self::$seen[] = Capsule::connection('worker_state')->transactionLevel();
    }

    public function backoff(int $attempt): int
    {
        return 0;
    }

    private function write(\Closure $begin, bool $throw): void
    {
        $begin();
        Capsule::connection('worker_state')->table('notes')->insert(['body' => $this->mode]);
        if ($throw) {
            throw new \RuntimeException('failed in the middle of a transaction');
        }
    }
}
