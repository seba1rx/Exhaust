<?php

declare(strict_types=1);

namespace Exhaust\Routing;

/**
 * Finds pairs of routes that the router can not tell apart.
 *
 * Two routes of the same method are ambiguous when they have the same number
 * of segments, the same number of literal segments (so they get the same
 * score in Router::match()) and every position is compatible: both literals
 * are equal, or at least one of them is a {param}.
 *
 *   /a/{x} vs /{y}/b      ambiguous (/a/b matches both with one literal each)
 *   /{a}   vs /{b}        ambiguous
 *   /users/me vs /users/{id}   not ambiguous: the literal route always wins
 *
 * Routes are grouped by method, segment count and literal count, and each
 * group is walked with a trie whose wildcard child holds the params, so a
 * large route file is checked in roughly linear time.
 */
final class AmbiguityDetector
{
    /** Trie key used for {param} segments */
    private const WILDCARD = "\0*";

    /** Trie key holding the routes that end at a node */
    private const LEAF = "\0leaf";

    /**
     * Lists every ambiguous pair.
     *
     * @param array<string, array<string, array<string, mixed>>> $routes routes by method then name (Route::all() format)
     * @return array<int, array{method: string, a: string, b: string, pathA: string, pathB: string, actionA: string, actionB: string}>
     */
    public static function find(array $routes): array
    {
        $pairs = [];
        foreach ($routes as $method => $routesForMethod) {
            foreach (self::buckets($routesForMethod) as $bucket) {
                array_push($pairs, ...self::pairsInBucket((string) $method, $bucket));
            }
        }
        return $pairs;
    }

    /**
     * Splits the path of a route into its segments.
     *
     * @param string $path e.g. /users/{id}
     * @return array<int, string> [] for the root path
     */
    public static function segments(string $path): array
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    /**
     * Tells whether a segment is a {param}.
     *
     * @param string $segment
     * @return bool
     */
    public static function isParam(string $segment): bool
    {
        return str_starts_with($segment, '{') && str_ends_with($segment, '}');
    }

    /**
     * Formats the action of a route for messages: Class@method or Class.
     *
     * @param array<string, mixed> $route
     * @return string
     */
    public static function action(array $route): string
    {
        $class = is_string($route['class'] ?? null) ? $route['class'] : get_debug_type($route['class'] ?? null);
        $function = $route['function'] ?? null;
        return $function === null ? $class : $class . '@' . $function;
    }

    /**
     * Groups routes that could collide: same segment count and literal count.
     *
     * @param array<string, array<string, mixed>> $routesForMethod routes by name
     * @return array<string, array<int, array{name: string, route: array<string, mixed>, segments: array<int, string>}>>
     */
    private static function buckets(array $routesForMethod): array
    {
        $buckets = [];
        foreach ($routesForMethod as $name => $route) {
            $segments = self::segments((string) ($route['path'] ?? ''));
            $literals = 0;
            foreach ($segments as $segment) {
                $literals += self::isParam($segment) ? 0 : 1;
            }
            $buckets[count($segments) . ':' . $literals][] = ['name' => (string) $name, 'route' => $route, 'segments' => $segments];
        }
        return $buckets;
    }

    /**
     * Finds the ambiguous pairs inside one bucket, inserting routes in declaration order.
     *
     * @param string $method
     * @param array<int, array{name: string, route: array<string, mixed>, segments: array<int, string>}> $bucket
     * @return array<int, array{method: string, a: string, b: string, pathA: string, pathB: string, actionA: string, actionB: string}>
     */
    private static function pairsInBucket(string $method, array $bucket): array
    {
        $pairs = [];
        $trie = [];
        foreach ($bucket as $index => $entry) {
            $previous = self::collect($trie, $entry['segments'], 0);
            sort($previous);
            foreach ($previous as $earlier) {
                $pairs[] = self::pair($method, $bucket[$earlier], $entry);
            }
            self::insert($trie, $entry['segments'], $index);
        }
        return $pairs;
    }

    /**
     * Collects the indexes of the routes already in the trie that are compatible with the segments.
     *
     * @param array<string, mixed> $node
     * @param array<int, string> $segments
     * @param int $position current segment
     * @return array<int, int> route indexes, in insertion order
     */
    private static function collect(array $node, array $segments, int $position): array
    {
        if ($position === count($segments)) {
            return $node[self::LEAF] ?? [];
        }

        $segment = $segments[$position];
        $children = [];
        if (self::isParam($segment)) {
            // inner nodes never hold LEAF: every route of a bucket has the same length
            $children = $node;
        } else {
            if (isset($node[$segment])) {
                $children[] = $node[$segment];
            }
            if (isset($node[self::WILDCARD])) {
                $children[] = $node[self::WILDCARD];
            }
        }

        $found = [];
        foreach ($children as $child) {
            foreach (self::collect($child, $segments, $position + 1) as $index) {
                $found[] = $index;
            }
        }
        return $found;
    }

    /**
     * Adds a route to the trie.
     *
     * @param array<string, mixed> $trie
     * @param array<int, string> $segments
     * @param int $index route index inside the bucket
     * @return void the route is stored at the leaf of its path
     */
    private static function insert(array &$trie, array $segments, int $index): void
    {
        $node = &$trie;
        foreach ($segments as $segment) {
            $key = self::isParam($segment) ? self::WILDCARD : $segment;
            $node[$key] ??= [];
            $node = &$node[$key];
        }
        $node[self::LEAF][] = $index;
    }

    /**
     * Builds the description of an ambiguous pair.
     *
     * @param string $method
     * @param array{name: string, route: array<string, mixed>} $a route declared first
     * @param array{name: string, route: array<string, mixed>} $b route declared later
     * @return array{method: string, a: string, b: string, pathA: string, pathB: string, actionA: string, actionB: string}
     */
    private static function pair(string $method, array $a, array $b): array
    {
        return [
            'method' => $method,
            'a' => $a['name'],
            'b' => $b['name'],
            'pathA' => (string) $a['route']['path'],
            'pathB' => (string) $b['route']['path'],
            'actionA' => self::action($a['route']),
            'actionB' => self::action($b['route']),
        ];
    }
}
