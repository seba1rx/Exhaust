<?php

declare(strict_types=1);

namespace tests\Exhaust\Cache;

use Exhaust\Cache\DatabaseCache;
use Exhaust\Security\LoginThrottle;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * DatabaseCache against a real MySQL. Skipped without EXHAUST_TEST_DB_HOST.
 */
final class DatabaseCacheTest extends TestCase
{
    private const TABLE = 'exhaust_cache_test';

    private int $now = 1_000_000;

    private DatabaseCache $cache;

    private Capsule $capsule;

    protected function setUp(): void
    {
        if (!getenv('EXHAUST_TEST_DB_HOST')) {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the database driver tests');
        }
        $this->capsule = new Capsule();
        $this->capsule->addConnection(self::config());
        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->dropIfExists(self::TABLE);
        DatabaseCache::createTable($schema, self::TABLE);
        $this->cache = new DatabaseCache($this->capsule->getConnection(), self::TABLE, fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        if (isset($this->capsule)) {
            $this->capsule->getConnection()->getSchemaBuilder()->dropIfExists(self::TABLE);
        }
    }

    /** @return array<string, string> */
    private static function config(): array
    {
        return [
            'driver' => 'mysql',
            'host' => (string) getenv('EXHAUST_TEST_DB_HOST'),
            'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
            'database' => getenv('EXHAUST_TEST_DB_DATABASE') ?: 'exhaust_test',
            'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
        ];
    }

    public function test_values_keep_their_type(): void
    {
        foreach (['i' => 7, 'z' => 0, 's' => "text \0 ñ", 'n' => null, 'f' => false, 'a' => ['x' => [1, 2.5]]] as $key => $value) {
            $this->assertTrue($this->cache->set($key, $value));
            $this->assertSame($value, $this->cache->get($key, 'missing'), $key);
            $this->assertTrue($this->cache->has($key), $key);
        }
        $this->assertSame('missing', $this->cache->get('other', 'missing'));
        $this->cache->set('s', 'replaced');
        $this->assertSame('replaced', $this->cache->get('s'));
    }

    public function test_keys_are_case_sensitive_and_may_be_long(): void
    {
        $this->cache->set('Key', 1);
        $this->cache->set('key', 2);
        $long = str_repeat('k', 500);
        $this->cache->set($long, 3);

        $this->assertSame([1, 2, 3], [$this->cache->get('Key'), $this->cache->get('key'), $this->cache->get($long)]);
    }

    public function test_expiry_ttl_and_delete(): void
    {
        $this->cache->set('a', 'v', 60);
        $this->cache->set('forever', 'v');
        $this->assertSame(60, $this->cache->ttl('a'));
        $this->assertNull($this->cache->ttl('forever'));
        $this->assertNull($this->cache->ttl('missing'));

        $this->now += 60;

        $this->assertFalse($this->cache->has('a'));
        $this->assertNull($this->cache->get('a'));
        $this->assertTrue($this->cache->has('forever'));
        $this->assertTrue($this->cache->delete('forever'));
        $this->assertFalse($this->cache->delete('forever'));
    }

    public function test_add_stores_only_when_missing_or_expired(): void
    {
        $this->assertTrue($this->cache->add('a', 'first', 10));
        $this->assertFalse($this->cache->add('a', 'second', 10));
        $this->assertSame('first', $this->cache->get('a'));

        $this->now += 10;

        $this->assertTrue($this->cache->add('a', 'third', 10));
        $this->assertSame('third', $this->cache->get('a'));
    }

    public function test_increment_keeps_the_first_expiry_and_restarts_after_it(): void
    {
        $this->assertSame(1, $this->cache->increment('n', 1, 60));
        $this->now += 20;
        $this->assertSame(3, $this->cache->increment('n', 2, 60));
        $this->assertSame(2, $this->cache->increment('n', -1));
        $this->assertSame(2, $this->cache->get('n'));
        $this->assertSame(40, $this->cache->ttl('n'));

        $this->now += 40;

        $this->assertSame(1, $this->cache->increment('n', 1, 60));
        $this->assertSame(60, $this->cache->ttl('n'));
        $this->cache->set('from-set', 5);
        $this->assertSame(6, $this->cache->increment('from-set'));
    }

    public function test_prune_deletes_only_expired_rows(): void
    {
        $this->cache->set('old', 1, 5);
        $this->cache->set('new', 1, 500);
        $this->cache->set('forever', 1);
        $this->now += 10;

        $this->assertSame(1, $this->cache->prune());
        $this->assertSame(2, $this->capsule->getConnection()->table(self::TABLE)->count());
    }

    public function test_concurrent_processes_never_exceed_the_login_limit(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'exhaust-dbthrottle-');
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n"
            . '$c = new Illuminate\Database\Capsule\Manager(); $c->addConnection(' . var_export(self::config(), true) . ");\n"
            . '$store = new Exhaust\Cache\DatabaseCache($c->getConnection(), ' . var_export(self::TABLE, true) . ");\n"
            . '$t = new Exhaust\Security\LoginThrottle(100, 60, null, "login", $store, maxPerIdentifier: 5);' . "\n"
            . 'echo $t->attempt("ana", "203.0.113." . $argv[1]) === null ? "blocked" : "verified";' . "\n");

        $processes = $outputs = [];
        for ($i = 1; $i <= 30; $i++) {
            $processes[$i] = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $script, (string) $i], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[$i] = $pipes;
        }
        $results = $errors = [];
        foreach ($processes as $i => $process) {
            $results[] = trim((string) stream_get_contents($outputs[$i][1]));
            $errors[] = trim((string) stream_get_contents($outputs[$i][2]));
            proc_close($process);
        }
        unlink($script);

        $counts = array_count_values($results);
        $this->assertSame(5, $counts['verified'] ?? 0, implode("\n", array_filter($errors)));
        $this->assertSame(25, $counts['blocked'] ?? 0, implode("\n", array_filter($errors)));
    }
}
