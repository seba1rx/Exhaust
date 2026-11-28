<?php

declare(strict_types=1);

namespace tests\Exhaust\Cache;

use Exhaust\Cache\ArrayCache;
use Exhaust\Cache\FileCache;
use Exhaust\Contracts\CacheBlueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CacheTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/exhaust-cache-test-' . bin2hex(random_bytes(4));
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$dir . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob(self::$dir . '/*') ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir(self::$dir);
    }

    /** @return array<string, array{0: \Closure(): CacheBlueprint}> */
    public static function stores(): array
    {
        return [
            'array' => [fn () => new ArrayCache()],
            'file' => [fn () => new FileCache(self::$dir . '/' . bin2hex(random_bytes(3)))],
        ];
    }

    #[DataProvider('stores')]
    public function test_set_get_has_delete(\Closure $make): void
    {
        $cache = $make();
        $this->assertNull($cache->get('k'));
        $this->assertSame('d', $cache->get('k', 'd'));

        $cache->set('k', ['a' => 1]);
        $this->assertTrue($cache->has('k'));
        $this->assertSame(['a' => 1], $cache->get('k'));
        $this->assertNull($cache->ttl('k'));

        $this->assertTrue($cache->delete('k'));
        $this->assertFalse($cache->has('k'));
    }

    #[DataProvider('stores')]
    public function test_add_only_when_missing(\Closure $make): void
    {
        $cache = $make();
        $this->assertTrue($cache->add('lock', 1, 60));
        $this->assertFalse($cache->add('lock', 2, 60));
        $this->assertSame(1, $cache->get('lock'));
    }

    #[DataProvider('stores')]
    public function test_increment_and_ttl(\Closure $make): void
    {
        $cache = $make();
        $this->assertSame(1, $cache->increment('c', 1, 30));
        $this->assertSame(4, $cache->increment('c', 3, 30));
        $ttl = $cache->ttl('c');
        $this->assertNotNull($ttl);
        $this->assertGreaterThan(25, $ttl);
    }

    public function test_array_cache_expiry_with_clock(): void
    {
        $now = 1000;
        $cache = new ArrayCache(function () use (&$now) { return $now; });
        $cache->set('k', 'v', 10);
        $now = 1009;
        $this->assertTrue($cache->has('k'));
        $now = 1010;
        $this->assertFalse($cache->has('k'));
    }

    public function test_file_cache_expired_entry_is_missing(): void
    {
        $cache = new FileCache(self::$dir . '/exp');
        $cache->set('k', 'v', 1);
        $file = glob(self::$dir . '/exp/*.cache')[0];
        file_put_contents($file, serialize([time() - 1, 'v']));
        $this->assertFalse($cache->has('k'));
        $this->assertTrue($cache->add('k', 'new'));
    }
}
