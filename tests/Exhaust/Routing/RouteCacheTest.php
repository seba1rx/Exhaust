<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Http\Middleware\HmacSignature;
use Exhaust\Routing\RouteCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RouteFixtures;

final class RouteCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/exhaust-routecache-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function writeRoutes(string $body): string
    {
        $file = $this->dir . '/config/routes.php';
        file_put_contents($file, "<?php\n" . $body);
        return $file;
    }

    public function test_round_trip(): void
    {
        $file = $this->writeRoutes('$r = new Exhaust\Routing\Route(); $r->get("/a/{id}", ["App\\\\A", "show"])->middleware(["throttle:60,60"])->name("a"); return $r->all();');
        $cache = $this->dir . '/storage/cache/routes.php';

        $compiled = RouteCache::compile($file);
        RouteCache::write($compiled, $cache);

        $this->assertSame($compiled['routes'], RouteCache::read($cache));
        $this->assertSame([realpath($file) => ['mtime' => filemtime($file), 'size' => filesize($file)]], $compiled['sources']);
        $this->assertTrue(RouteCache::clear($cache));
        $this->assertNull(RouteCache::read($cache));
        $this->assertFalse(RouteCache::clear($cache));
    }

    public function test_change_in_an_included_file_invalidates_the_cache(): void
    {
        file_put_contents($this->dir . '/config/admin.php', '<?php $r->get("/admin", ["App\\\\Admin"]);');
        $file = $this->writeRoutes('$r = new Exhaust\Routing\Route(); require __DIR__ . "/admin.php"; return $r->all();');
        $cache = $this->dir . '/cache.php';

        $compiled = RouteCache::compile($file);
        RouteCache::write($compiled, $cache);
        $this->assertArrayHasKey(realpath($this->dir . '/config/admin.php'), $compiled['sources']);
        $this->assertNotNull(RouteCache::read($cache));

        touch($this->dir . '/config/admin.php', time() + 10);
        $this->assertNull(RouteCache::read($cache));

        unlink($this->dir . '/config/admin.php');
        $this->assertNull(RouteCache::read($cache));
    }

    public function test_edit_in_the_same_second_that_changes_the_size_invalidates(): void
    {
        $file = $this->writeRoutes('return ["GET" => []];');
        $cache = $this->dir . '/cache.php';
        RouteCache::write(RouteCache::compile($file), $cache);
        $mtime = filemtime($file);

        file_put_contents($file, "<?php\nreturn ['GET' => [], 'POST' => []];");
        touch($file, $mtime);

        $this->assertNull(RouteCache::read($cache));
    }

    public function test_corrupt_or_other_version_is_ignored(): void
    {
        $cache = $this->dir . '/cache.php';

        file_put_contents($cache, '<?php return [');
        $this->assertNull(RouteCache::read($cache));

        file_put_contents($cache, '<?php return ["version" => 1, "sources" => [], "routes" => []];');
        $this->assertNull(RouteCache::read($cache));

        file_put_contents($cache, '<?php return "nope";');
        $this->assertNull(RouteCache::read($cache));
    }

    public function test_compile_rejects_a_file_without_array(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        RouteCache::compile($this->writeRoutes('return null;'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function uncacheable(): array
    {
        return [
            'closure middleware' => [['pipeline' => [static fn ($r, $n) => $n($r)]], 'Route POST /hook can not be cached: pipeline[0] is a Closure'],
            'middleware instance' => [['pipeline' => ['throttle:1,1', new HmacSignature('s')]], 'pipeline[1] is a ' . HmacSignature::class . ' instance'],
            'class not a string' => [['class' => ['App\\X']], 'class is a array, expected a class name'],
            'object in another key' => [['middlewares' => ['Auth', new \stdClass()]], 'middlewares[1] is a stdClass instance'],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('uncacheable')]
    public function test_uncacheable_routes_are_rejected_with_their_location(array $override, string $message): void
    {
        $route = $override + RouteFixtures::route('/hook', 'App\\Hook');
        $cache = $this->dir . '/cache.php';

        try {
            RouteCache::write(['routes' => ['POST' => ['hook' => $route]], 'sources' => []], $cache);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertFileDoesNotExist($cache);
    }
}
