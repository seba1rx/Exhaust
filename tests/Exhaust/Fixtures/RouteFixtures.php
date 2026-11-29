<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

/**
 * Route sets shared by the router, detector and performance tests.
 */
final class RouteFixtures
{
    /** Modules of the app-style set; 30 modules x 11 routes = 330 routes */
    private const MODULES = 30;

    /**
     * Builds 330 routes shaped like a real CRUD app (one module per prefix).
     *
     * Every pair differs in a literal segment at the same position, so both the
     * 1.1 rule and the relaxed 1.2 rule accept the set.
     *
     * @return array<string, array<string, array<string, mixed>>> Route::all() format
     */
    public static function appRoutes(): array
    {
        $routes = ['GET' => [], 'POST' => [], 'PUT' => [], 'PATCH' => [], 'DELETE' => []];
        for ($i = 0; $i < self::MODULES; $i++) {
            $m = 'module' . $i;
            $class = 'App\\Controllers\\Module' . $i;
            $routes['GET']["{$m}.index"] = self::route("/{$m}", $class, 'index');
            $routes['GET']["{$m}.list"] = self::route("/{$m}/list", $class, 'list');
            $routes['GET']["{$m}.show"] = self::route("/{$m}/show/{id}", $class, 'show');
            $routes['GET']["{$m}.edit"] = self::route("/{$m}/edit/{id}", $class, 'edit');
            $routes['GET']["{$m}.items"] = self::route("/{$m}/items/{id}/{item}", $class, 'items');
            $routes['GET']["{$m}.report"] = self::route("/{$m}/report/{year}/{month}", $class, 'report');
            $routes['POST']["{$m}.store"] = self::route("/{$m}/store", $class, 'store');
            $routes['POST']["{$m}.import"] = self::route("/{$m}/import/{batch}", $class, 'import');
            $routes['PUT']["{$m}.update"] = self::route("/{$m}/update/{id}", $class, 'update');
            $routes['PATCH']["{$m}.toggle"] = self::route("/{$m}/toggle/{id}", $class, 'toggle');
            $routes['DELETE']["{$m}.delete"] = self::route("/{$m}/delete/{id}", $class, 'delete');
        }
        return $routes;
    }

    /**
     * Builds a random route set with a fixed seed, dense enough to contain ambiguities.
     *
     * @param int $seed seed for mt_rand, so every run gets the same set
     * @param int $count number of routes
     * @return array<string, array<string, array<string, mixed>>> Route::all() format
     */
    public static function randomRoutes(int $seed, int $count = 40): array
    {
        mt_srand($seed);
        $literals = ['a', 'b', 'c'];
        $params = ['{x}', '{y}'];
        $routes = ['GET' => [], 'POST' => []];
        for ($i = 0; $i < $count; $i++) {
            $segments = [];
            $length = mt_rand(0, 3);
            for ($s = 0; $s < $length; $s++) {
                $segments[] = mt_rand(0, 1) === 0
                    ? $literals[mt_rand(0, count($literals) - 1)]
                    : $params[mt_rand(0, count($params) - 1)];
            }
            $method = mt_rand(0, 3) === 0 ? 'POST' : 'GET';
            $routes[$method]["r{$i}"] = self::route('/' . implode('/', $segments), 'C' . $i, 'f');
        }
        mt_srand();
        return $routes;
    }

    /**
     * Builds one route definition.
     *
     * @param string $path
     * @param string $class
     * @param string $function
     * @return array<string, mixed>
     */
    public static function route(string $path, string $class = 'C', ?string $function = 'f'): array
    {
        return ['path' => $path, 'class' => $class, 'function' => $function, 'type' => 'spa', 'pipeline' => []];
    }
}
