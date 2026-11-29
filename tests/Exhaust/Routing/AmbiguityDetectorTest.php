<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Routing\AmbiguityDetector;
use Exhaust\Routing\AmbiguousRoutesException;
use Exhaust\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RouteFixtures;

final class AmbiguityDetectorTest extends TestCase
{
    /**
     * Pairwise reference of the 1.2 rule: same method, same segment count,
     * same literal count and every position compatible.
     *
     * @param array<string, array<string, array<string, mixed>>> $routes
     * @return array<int, string> "METHOD a b" per pair
     */
    private static function naiveNewRule(array $routes): array
    {
        return self::naive($routes, static function (array $a, array $b): bool {
            $literals = static fn (array $s): int => count(array_filter($s, static fn (string $x): bool => !AmbiguityDetector::isParam($x)));
            if ($literals($a) !== $literals($b)) {
                return false;
            }
            foreach ($a as $i => $segment) {
                if (!AmbiguityDetector::isParam($segment) && !AmbiguityDetector::isParam($b[$i]) && $segment !== $b[$i]) {
                    return false;
                }
            }
            return true;
        });
    }

    /**
     * Pairwise reference of the 1.1 rule: ambiguous unless some position has two different literals.
     *
     * @param array<string, array<string, array<string, mixed>>> $routes
     * @return array<int, string>
     */
    private static function naiveOldRule(array $routes): array
    {
        return self::naive($routes, static function (array $a, array $b): bool {
            foreach ($a as $i => $segment) {
                if (!AmbiguityDetector::isParam($segment) && !AmbiguityDetector::isParam($b[$i]) && $segment !== $b[$i]) {
                    return false;
                }
            }
            return true;
        });
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $routes
     * @param callable(array<int, string>, array<int, string>): bool $ambiguous
     * @return array<int, string>
     */
    private static function naive(array $routes, callable $ambiguous): array
    {
        $pairs = [];
        foreach ($routes as $method => $byName) {
            $names = array_keys($byName);
            foreach ($names as $i => $a) {
                for ($j = $i + 1; $j < count($names); $j++) {
                    $b = $names[$j];
                    $sa = AmbiguityDetector::segments($byName[$a]['path']);
                    $sb = AmbiguityDetector::segments($byName[$b]['path']);
                    if (count($sa) === count($sb) && $ambiguous($sa, $sb)) {
                        $pairs[] = "{$method} {$a} {$b}";
                    }
                }
            }
        }
        sort($pairs);
        return $pairs;
    }

    /**
     * @param array<int, array{method: string, a: string, b: string}> $pairs
     * @return array<int, string>
     */
    private static function keys(array $pairs): array
    {
        $keys = array_map(static fn (array $p): string => "{$p['method']} {$p['a']} {$p['b']}", $pairs);
        sort($keys);
        return $keys;
    }

    /**
     * @param array<int, string> $paths
     * @param string $method
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function routes(array $paths, string $method = 'GET'): array
    {
        $routes = [$method => []];
        foreach ($paths as $i => $path) {
            $routes[$method]["r{$i}"] = RouteFixtures::route($path, 'C' . $i);
        }
        return $routes;
    }

    /** @return array<int, array{int}> */
    public static function seeds(): array
    {
        return array_map(static fn (int $seed): array => [$seed], range(1, 50));
    }

    #[DataProvider('seeds')]
    public function test_detector_matches_pairwise_reference(int $seed): void
    {
        $routes = RouteFixtures::randomRoutes($seed);

        $this->assertSame(self::naiveNewRule($routes), self::keys(AmbiguityDetector::find($routes)));
    }

    #[DataProvider('seeds')]
    public function test_everything_the_old_rule_accepted_is_still_accepted(int $seed): void
    {
        $routes = RouteFixtures::randomRoutes($seed);

        $this->assertSame([], array_diff(self::naiveNewRule($routes), self::naiveOldRule($routes)));
    }

    /** @return array<string, array{array<int, string>}> */
    public static function ambiguousSets(): array
    {
        return [
            'crossed literal and param' => [['/a/{x}', '/{y}/b']],
            'two params' => [['/{a}', '/{b}']],
            'exact duplicate' => [['/users/{id}', '/users/{id}']],
            'two roots' => [['/', '/']],
        ];
    }

    /** @param array<int, string> $paths */
    #[DataProvider('ambiguousSets')]
    public function test_detects_ambiguous_pairs(array $paths): void
    {
        $pairs = AmbiguityDetector::find(self::routes($paths));

        $this->assertCount(1, $pairs);
        $this->assertSame(['method' => 'GET', 'a' => 'r0', 'b' => 'r1', 'pathA' => $paths[0], 'pathB' => $paths[1], 'actionA' => 'C0@f', 'actionB' => 'C1@f'], $pairs[0]);
    }

    /** @return array<string, array{array<string, array<string, array<string, mixed>>>}> */
    public static function acceptedSets(): array
    {
        return [
            'literal beats param' => [self::routes(['/users/me', '/users/{id}'])],
            'different literals' => [self::routes(['/a/b', '/a/c'])],
            'different segment count' => [self::routes(['/{a}', '/{a}/{b}'])],
            'different method' => [['GET' => ['g' => RouteFixtures::route('/{a}')], 'POST' => ['p' => RouteFixtures::route('/{b}')]]],
            'app-style set' => [RouteFixtures::appRoutes()],
        ];
    }

    /** @param array<string, array<string, array<string, mixed>>> $routes */
    #[DataProvider('acceptedSets')]
    public function test_accepts_routes_that_can_be_told_apart(array $routes): void
    {
        $this->assertSame([], AmbiguityDetector::find($routes));
    }

    public function test_lists_every_pair(): void
    {
        $this->assertCount(3, AmbiguityDetector::find(self::routes(['/{a}', '/{b}', '/{c}'])));
    }

    public function test_router_throws_ambiguous_routes_exception_by_default(): void
    {
        try {
            new Router(self::routes(['/a/{x}', '/{y}/b', '/{p}', '/{q}']));
            $this->fail('Expected AmbiguousRoutesException');
        } catch (\Exception $e) {
            $this->assertInstanceOf(AmbiguousRoutesException::class, $e);
            $this->assertCount(2, $e->pairs());
            $this->assertStringContainsString("'/a/{x}' (C0@f) y '/{y}/b' (C1@f)", $e->getMessage());
            $this->assertStringContainsString('(+1 más)', $e->getMessage());
        }
    }

    public function test_router_without_check_does_not_throw_and_reports_ambiguities(): void
    {
        $router = new Router(self::routes(['/{a}', '/{b}']), checkAmbiguity: false);

        $this->assertCount(1, $router->ambiguities());
        $this->expectException(AmbiguousRoutesException::class);
        $router->assertUnambiguous();
    }
}
