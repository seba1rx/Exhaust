<?php

declare(strict_types=1);

namespace tests\Exhaust\Console;

use Exhaust\App;
use Exhaust\Console\Kernel;
use Exhaust\Routing\AmbiguousRoutesException;
use Exhaust\Routing\RouteCache;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class RouteCommandsTest extends TestCase
{
    private const AMBIGUOUS = '$r = new Exhaust\Routing\Route(); $r->get("/a/{x}", ["App\\\\A", "x"]); $r->get("/{y}/b", ["App\\\\B", "y"]); return $r->all();';
    private const CLEAN = '$r = new Exhaust\Routing\Route(); $r->get("/users/me", ["App\\\\Users", "me"]); $r->get("/users/{id}", ["App\\\\Users", "show"])->readOnlySession(); return $r->all();';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/exhaust-routecmd-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0775, true);
        Paths::setBase($this->root);
    }

    protected function tearDown(): void
    {
        Paths::setBase(null);
        \Exhaust\Http\Pipeline::resetAliases();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function routes(string $body): void
    {
        file_put_contents($this->root . '/config/routes.php', "<?php\n" . $body);
    }

    /** @return array{0: int, 1: string} */
    private function call(string $command): array
    {
        $out = new BufferedOutput();
        $code = (new Kernel())->withDefaults()->call($command, [], $out);
        return [$code, $out->fetch()];
    }

    public function test_route_check_exit_codes(): void
    {
        $this->routes(self::CLEAN);
        $this->assertSame([0, "No ambiguous routes\n"], $this->call('route:check'));

        $this->routes(self::AMBIGUOUS);
        [$code, $output] = $this->call('route:check');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('/a/{x}', $output);
        $this->assertStringContainsString('App\\B@y', $output);
    }

    public function test_route_cache_and_clear(): void
    {
        $this->routes(self::CLEAN);
        $cache = $this->root . '/storage/cache/routes.php';

        $this->assertSame(0, $this->call('route:cache')[0]);
        $this->assertCount(2, RouteCache::read($cache)['GET']);

        $this->assertStringContainsString('cleared', $this->call('route:clear')[1]);
        $this->assertFileDoesNotExist($cache);
    }

    public function test_route_cache_fails_without_file_on_ambiguity_or_closures(): void
    {
        $cache = $this->root . '/storage/cache/routes.php';
        $this->routes(self::CLEAN);
        $this->call('route:cache');

        $this->routes(self::AMBIGUOUS);
        [$code, $output] = $this->call('route:cache');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ambiguous', $output);
        $this->assertFileDoesNotExist($cache);

        $this->routes('$r = new Exhaust\Routing\Route(); $r->post("/h", ["App\\\\H"])->middleware(fn ($q, $n) => $n($q)); return $r->all();');
        [$code, $output] = $this->call('route:cache');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('pipeline[0] is a Closure', $output);
        $this->assertFileDoesNotExist($cache);
    }

    public function test_a_middleware_that_can_not_be_built_is_reported_before_the_first_request(): void
    {
        $this->routes('$r = new Exhaust\Routing\Route(); $r->post("/a", ["App\\\\H"])->middleware("throttle:x,60"); '
            . '$r->post("/b", ["App\\\\H"])->middleware("no-such-alias"); $r->post("/c", ["App\\\\H"])->middleware("throttle:60,60"); return $r->all();');

        [$code, $output] = $this->call('route:check');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('throttle:x,60', $output);
        $this->assertStringContainsString('no-such-alias', $output);
        $this->assertStringNotContainsString('throttle:60,60', $output);

        [$code, $output] = $this->call('route:cache');
        $this->assertSame(0, $code, 'the cache is written: bootstrap.php may register aliases the CLI lacks');
        $this->assertStringContainsString('no-such-alias', $output);
    }

    public function test_route_cache_warns_about_aliases_registered_in_routes_php(): void
    {
        $alias = 'cachetest' . bin2hex(random_bytes(3));
        $this->routes('Exhaust\Http\Pipeline::alias("' . $alias . '", Exhaust\Http\Middleware\IpAllowlist::class); ' . self::CLEAN);

        [$code, $output] = $this->call('route:cache');

        $this->assertSame(0, $code, 'the cache is written anyway');
        $this->assertStringContainsString($alias, $output);
        $this->assertStringContainsString('bootstrap.php', $output);
        $this->assertSame(\Exhaust\Http\Middleware\IpAllowlist::class, \Exhaust\Http\Pipeline::aliases()[$alias]);
    }

    public function test_route_list_shows_ambiguous_routes_and_session_mode(): void
    {
        $this->routes(self::AMBIGUOUS);
        [$code, $output] = $this->call('route:list');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('/{y}/b', $output);

        $this->routes(self::CLEAN);
        $this->assertStringContainsString('readonly', $this->call('route:list')[1]);
    }

    public function test_app_uses_fresh_cache_without_checking_ambiguity(): void
    {
        $this->routes(self::AMBIGUOUS);
        $app = App::getInstance();
        $app->conf = (object) ['debug' => (object) ['backend' => true]];
        $load = new \ReflectionMethod(App::class, 'loadRouter');

        try {
            $load->invoke($app);
            $this->fail('routes.php is checked in debug');
        } catch (AmbiguousRoutesException) {
        }

        RouteCache::write(RouteCache::compile(Paths::config('routes.php')), Paths::storage('cache/routes.php'));
        $router = $load->invoke($app);

        $this->assertInstanceOf(Router::class, $router);
        $this->assertSame('/a/{x}', $router->match('GET', '/a/b')['path']);
    }
}
