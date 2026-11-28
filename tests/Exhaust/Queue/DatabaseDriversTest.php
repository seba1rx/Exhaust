<?php

declare(strict_types=1);

namespace tests\Exhaust\Queue;

use Exhaust\DB\Migrations\Migration;
use Exhaust\DB\Migrations\MigrationRunner;
use Exhaust\Idempotency\DatabaseIdempotencyStore;
use Exhaust\Queue\Drivers\DatabaseQueue;
use Exhaust\Queue\Queue;
use Exhaust\Queue\Worker;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RecordingJob;

/**
 * Runs against a real MySQL when these env vars are set (skipped otherwise):
 *   EXHAUST_TEST_DB_HOST, EXHAUST_TEST_DB_PORT, EXHAUST_TEST_DB_DATABASE,
 *   EXHAUST_TEST_DB_USERNAME, EXHAUST_TEST_DB_PASSWORD
 * The tables are created with a random prefix and dropped afterwards.
 */
final class DatabaseDriversTest extends TestCase
{
    private static ?Connection $db = null;
    private static string $prefix = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        self::$prefix = 'exh_' . bin2hex(random_bytes(3)) . '_';
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $host,
            'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
            'database' => getenv('EXHAUST_TEST_DB_DATABASE') ?: 'exhaust_test',
            'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => self::$prefix,
        ], 'exhaust_test');
        self::$db = $capsule->getConnection('exhaust_test');

        DatabaseQueue::createTables(self::$db->getSchemaBuilder());
        DatabaseIdempotencyStore::createTable(self::$db->getSchemaBuilder());
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        foreach (['jobs', 'failed_jobs', 'idempotency_keys'] as $table) {
            self::$db->getSchemaBuilder()->dropIfExists($table);
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the database driver tests');
        }
        self::$db->table('jobs')->delete();
        self::$db->table('failed_jobs')->delete();
        self::$db->table('idempotency_keys')->delete();
        RecordingJob::$log = [];
        RecordingJob::$attempts = [];
        RecordingJob::$failedCalls = [];
    }

    protected function tearDown(): void
    {
        Queue::use(null);
    }

    public function test_push_pop_delete(): void
    {
        $queue = new DatabaseQueue(self::$db);
        $id = $queue->push('webhooks', '{"a":1}');

        $this->assertNotNull($id);
        $this->assertSame(1, $queue->size('webhooks'));

        $job = $queue->pop('webhooks');
        $this->assertSame($id, $job->id);
        $this->assertSame(1, $job->attempts);
        $this->assertNull($queue->pop('webhooks'), 'reserved job is not handed out twice');

        $queue->delete($job);
        $this->assertSame(0, $queue->size('webhooks'));
    }

    public function test_unique_key_and_delay(): void
    {
        $queue = new DatabaseQueue(self::$db);
        $this->assertNotNull($queue->push('q', 'p', 0, 'evt-1'));
        $this->assertNull($queue->push('q', 'p', 0, 'evt-1'));
        $this->assertNotNull($queue->push('q', 'p', 3600, 'evt-2'));

        $queue->delete($queue->pop('q'));
        $this->assertNull($queue->pop('q'), 'delayed job not available yet');
    }

    public function test_release_and_expired_reservation(): void
    {
        $queue = new DatabaseQueue(self::$db);
        $queue->push('q', 'p');
        $job = $queue->pop('q');
        $queue->release($job, 0);

        $again = $queue->pop('q');
        $this->assertSame(2, $again->attempts);

        self::$db->table('jobs')->update(['reserved_at' => time() - 1000]);
        $this->assertSame(3, $queue->pop('q', 90)->attempts, 'stale reservation is picked up again');
    }

    public function test_fail_retry_forget_flush(): void
    {
        $queue = new DatabaseQueue(self::$db);
        $queue->push('q', 'payload-1');
        $queue->fail($queue->pop('q'), new \RuntimeException('bad'));

        $failed = $queue->failed();
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('bad', $failed[0]['exception']);
        $this->assertSame(0, $queue->size('q'));

        $this->assertTrue($queue->retry($failed[0]['id']));
        $this->assertSame('payload-1', $queue->pop('q')->payload);
        $this->assertSame([], $queue->failed());

        $queue->fail($queue->pop('q', 0), new \RuntimeException('x'));
        $this->assertTrue($queue->forget($queue->failed()[0]['id']));
        $queue->push('q', 'p');
        $queue->fail($queue->pop('q'), new \RuntimeException('y'));
        $this->assertSame(1, $queue->flushFailed());
    }

    public function test_worker_end_to_end(): void
    {
        $driver = new DatabaseQueue(self::$db);
        Queue::use($driver);
        Queue::push(new RecordingJob('db-job'), 'webhooks');

        (new Worker($driver))->runNextJob(['webhooks']);

        $this->assertSame(['db-job@none'], RecordingJob::$log);
        $this->assertSame(0, $driver->size('webhooks'));
    }

    public function test_idempotency_store(): void
    {
        $store = new DatabaseIdempotencyStore(self::$db);

        $this->assertTrue($store->claim('uber:e1', 60));
        $this->assertFalse($store->claim('uber:e1', 60));
        $this->assertTrue($store->has('uber:e1'));

        $store->release('uber:e1');
        $this->assertTrue($store->claim('uber:e1', 60));

        self::$db->table('idempotency_keys')->update(['expires_at' => time() - 1]);
        $this->assertTrue($store->claim('uber:e1', 60), 'expired key can be claimed again');

        self::$db->table('idempotency_keys')->update(['expires_at' => time() - 1]);
        $this->assertSame(1, $store->prune());
    }

    public function test_migrations_migrate_status_rollback(): void
    {
        $dir = sys_get_temp_dir() . '/exhaust-mig-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents($dir . '/2026_01_01_000000_create_widgets_table.php', <<<'PHP'
<?php
return new class extends Exhaust\DB\Migrations\Migration {
    public function up(): void
    {
        $this->schema()->create('widgets', function (Illuminate\Database\Schema\Blueprint $t) { $t->id(); });
    }
    public function down(): void
    {
        $this->schema()->dropIfExists('widgets');
    }
};
PHP);

        try {
            $runner = new MigrationRunner($dir, self::$db, 'migrations');
            $this->assertSame(['2026_01_01_000000_create_widgets_table'], $runner->migrate());
            $this->assertTrue(self::$db->getSchemaBuilder()->hasTable('widgets'));
            $this->assertSame([], $runner->migrate(), 'nothing pending the second time');
            $this->assertSame([['name' => '2026_01_01_000000_create_widgets_table', 'ran' => true, 'batch' => 1]], $runner->status());

            $this->assertSame(['2026_01_01_000000_create_widgets_table'], $runner->rollback());
            $this->assertFalse(self::$db->getSchemaBuilder()->hasTable('widgets'));
            $this->assertFalse($runner->status()[0]['ran']);
        } finally {
            self::$db->getSchemaBuilder()->dropIfExists('widgets');
            self::$db->getSchemaBuilder()->dropIfExists('migrations');
            Migration::useConnection(null);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
