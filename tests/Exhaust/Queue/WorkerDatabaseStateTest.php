<?php

declare(strict_types=1);

namespace tests\Exhaust\Queue;

use Exhaust\Queue\Drivers\DatabaseQueue;
use Exhaust\Queue\Queue;
use Exhaust\Queue\Worker;
use Exhaust\Queue\WorkerOptions;
use Exhaust\Tenancy\Tenant;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\DbStateJob;

/**
 * What one job leaves in the database session must not reach the worker or the next job.
 * Needs MySQL (EXHAUST_TEST_DB_*). `$observer` is a second connection: it only sees what was committed.
 */
final class WorkerDatabaseStateTest extends TestCase
{
    private Connection $db;
    private Connection $observer;
    private DatabaseQueue $queue;
    private mixed $previousGlobal = null;

    protected function setUp(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the database tests');
        }
        $config = [
            'driver' => 'mysql',
            'host' => $host,
            'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
            'database' => getenv('EXHAUST_TEST_DB_DATABASE') ?: 'exhaust_test',
            'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => 'exh_' . bin2hex(random_bytes(3)) . '_',
        ];
        $this->previousGlobal = \Closure::bind(static fn () => Capsule::$instance, null, Capsule::class)();
        $capsule = new Capsule();
        $capsule->addConnection($config, 'worker_state');
        $capsule->addConnection($config, 'observer');
        $capsule->setAsGlobal();
        $this->db = $capsule->getConnection('worker_state');
        $this->observer = $capsule->getConnection('observer');

        DatabaseQueue::createTables($this->db->getSchemaBuilder());
        $this->db->getSchemaBuilder()->create('notes', fn ($t) => $t->string('body'));
        $this->queue = new DatabaseQueue($this->db);
        Queue::use($this->queue);
        DbStateJob::$seen = [];
        Tenant::clear();
        Tenant::forgetListeners();
    }

    protected function tearDown(): void
    {
        Queue::use(null);
        Tenant::clear();
        Tenant::forgetListeners();
        if (!isset($this->db)) {
            return;
        }
        while ($this->db->transactionLevel() > 0) {
            $this->db->rollBack();
        }
        $this->db->disconnect();
        foreach (['jobs', 'failed_jobs', 'notes', 'session_tenant'] as $table) {
            $this->observer->getSchemaBuilder()->dropIfExists($table);
        }
        $this->observer->disconnect();
        \Closure::bind(fn (mixed $previous) => Capsule::$instance = $previous, null, Capsule::class)($this->previousGlobal);
    }

    /** @return iterable<string, array{string}> */
    public static function leaks(): iterable
    {
        yield 'the job throws inside a transaction' => ['throw'];
        yield 'the job returns without committing' => ['return'];
        yield 'a transaction opened with plain SQL' => ['raw'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('leaks')]
    public function test_an_open_transaction_is_rolled_back_and_the_job_is_retried(string $mode): void
    {
        Queue::push(new DbStateJob($mode));

        (new Worker($this->queue))->runNextJob(['default']);

        $row = $this->observer->table('jobs')->first();
        $this->assertNotNull($row, 'the job is still queued: it did not finish');
        $this->assertNull($row->reserved_at, 'the release was committed');
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame(0, $this->observer->table('notes')->count());
        $this->assertSame(0, $this->db->transactionLevel());
        $this->assertFalse($this->db->getPdo()->inTransaction());
    }

    public function test_the_failed_hook_runs_outside_the_transaction_of_the_job(): void
    {
        $job = new DbStateJob('throw');
        $job->tries = 1;
        Queue::push($job);

        (new Worker($this->queue))->runNextJob(['default']);

        $this->assertSame([0], DbStateJob::$seen);
        $this->assertSame(1, $this->observer->table('failed_jobs')->count());
        $this->assertSame(0, $this->observer->table('jobs')->count());
    }

    public function test_a_transaction_left_by_the_failed_hook_is_rolled_back(): void
    {
        $job = new DbStateJob('hook');
        $job->tries = 1;
        Queue::push($job);

        (new Worker($this->queue))->runNextJob(['default']);

        $this->assertSame(0, $this->db->transactionLevel());
        $this->assertSame(0, $this->observer->table('notes')->count());
    }

    /**
     * A listener that keeps the tenant in the database session, as row level security does.
     * PostgreSQL reverts set_config() on rollback; a transactional table behaves the same way.
     */
    public function test_the_session_of_the_database_matches_the_tenant_after_a_rollback(): void
    {
        $this->db->getSchemaBuilder()->create('session_tenant', fn ($t) => $t->string('tenant'));
        $this->db->table('session_tenant')->insert(['tenant' => '']);
        Tenant::onChange(fn ($new) => Capsule::connection('worker_state')->table('session_tenant')->update(['tenant' => (string) $new]));
        Tenant::run(7, fn () => Queue::push(new DbStateJob('return')));

        (new Worker($this->queue))->runNextJob(['default']);

        $this->assertSame('', $this->observer->table('session_tenant')->value('tenant'));
    }

    public function test_a_job_can_use_the_pdo_first_thing_on_a_fresh_connection(): void
    {
        // the queue on another connection: nothing else reopens the job's connection before it
        $queue = new DatabaseQueue($this->observer);
        Queue::use($queue);
        Queue::push(new DbStateJob('variable'));
        Queue::push(new DbStateJob('pdo'));

        (new Worker($queue))->run(new WorkerOptions(stopWhenEmpty: true, freshConnection: true));

        $this->assertSame([null], DbStateJob::$seen);
        $this->assertSame(0, $this->observer->table('failed_jobs')->count());
    }

    public function test_a_transaction_of_the_caller_is_left_alone(): void
    {
        Queue::push(new DbStateJob('read'));
        $this->db->beginTransaction();

        (new Worker($this->queue))->runNextJob(['default']);

        $this->assertSame(1, $this->db->transactionLevel());
    }

    public function test_session_settings_survive_between_jobs_by_default(): void
    {
        Queue::push(new DbStateJob('variable'));
        Queue::push(new DbStateJob('read'));

        (new Worker($this->queue))->run(new WorkerOptions(stopWhenEmpty: true));

        $this->assertSame(['from another job'], DbStateJob::$seen);
    }

    public function test_fresh_connection_starts_every_job_with_a_new_session(): void
    {
        Queue::push(new DbStateJob('variable'));
        Queue::push(new DbStateJob('read'));

        (new Worker($this->queue))->run(new WorkerOptions(stopWhenEmpty: true, freshConnection: true));

        $this->assertSame([null], DbStateJob::$seen);
        $this->assertSame(0, $this->observer->table('jobs')->count());
    }
}
