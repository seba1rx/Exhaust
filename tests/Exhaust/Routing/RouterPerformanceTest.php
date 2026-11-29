<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Routing\Router;
use Exhaust\Tools\StringTool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RouteFixtures;

/**
 * Excluded by default (phpunit.xml); run with --group performance.
 */
#[Group('performance')]
final class RouterPerformanceTest extends TestCase
{
    private const RUNS = 30;

    /**
     * Reproduces what `new Router()` cost in 1.1: normalizing every route and
     * comparing every pair of routes.
     *
     * @param array<string, array<string, array<string, mixed>>> $routes
     * @return void the work is done and discarded
     */
    private static function legacyConstruct(array $routes): void
    {
        $normalized = [];
        foreach (Router::METHODS as $method) {
            foreach ($routes[$method] ?? [] as $name => $route) {
                $route['name'] = $name;
                $route['type'] ??= 'spa';
                $normalized[$method][$name] = $route;
            }
        }
        $segments = static fn (string $p): array => trim($p, '/') === '' ? [] : explode('/', trim($p, '/'));
        foreach ($normalized as $byName) {
            $names = array_keys($byName);
            foreach ($names as $i => $a) {
                $sa = $segments($byName[$a]['path']);
                for ($j = $i + 1; $j < count($names); $j++) {
                    $sb = $segments($byName[$names[$j]]['path']);
                    if (count($sa) !== count($sb)) {
                        continue;
                    }
                    foreach ($sa as $k => $segment) {
                        $pa = StringTool::isWrappedBetween(haystack: $segment, firstChar: '{', finalChar: '}');
                        $pb = StringTool::isWrappedBetween(haystack: $sb[$k], firstChar: '{', finalChar: '}');
                        if (!$pa && !$pb && $segment !== $sb[$k]) {
                            break;
                        }
                    }
                }
            }
        }
    }

    /**
     * Median duration of a callable in milliseconds.
     *
     * @param callable(): mixed $fn
     * @return float
     */
    private static function median(callable $fn): float
    {
        $fn();
        $times = [];
        for ($i = 0; $i < self::RUNS; $i++) {
            $start = hrtime(true);
            $fn();
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);
        return $times[intdiv(self::RUNS, 2)];
    }

    public function test_router_with_330_routes_is_much_faster_than_1_1(): void
    {
        $routes = RouteFixtures::appRoutes();
        $legacy = self::median(static fn () => self::legacyConstruct($routes));
        $checked = self::median(static fn () => new Router($routes));
        $unchecked = self::median(static fn () => new Router($routes, checkAmbiguity: false));

        fwrite(STDERR, sprintf("\n[router 330 routes] 1.1: %.3f ms | 1.2 with check: %.3f ms | 1.2 without check: %.3f ms\n", $legacy, $checked, $unchecked));

        $this->assertGreaterThanOrEqual(5, $legacy / $checked, 'with check');
        $this->assertGreaterThanOrEqual(10, $legacy / $unchecked, 'without check');
    }
}
