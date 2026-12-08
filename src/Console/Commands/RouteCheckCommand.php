<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Http\Pipeline;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;

/**
 * route:check — lists the ambiguous route pairs of config/routes.php and the middlewares that can not
 * be built (a typo in an alias or in its arguments); exit 1 when there are any.
 *
 * Meant for CI: in production App skips the check at runtime.
 */
final class RouteCheckCommand extends Command
{
    public string $signature = 'route:check';
    public string $description = 'Fails on ambiguous routes or middlewares that can not be built (run it in CI)';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $routes = require Paths::config('routes.php');
        $pairs = (new Router($routes, checkAmbiguity: false))->ambiguities();
        $broken = self::brokenMiddlewares($routes);
        if ($broken !== []) {
            $this->table(['Method', 'Path', 'Middleware', 'Error'], $broken);
            $this->error(count($broken) . ' middleware(s) can not be built: these routes would answer 500');
        }
        if ($pairs === []) {
            $this->info('No ambiguous routes');
            return $broken === [] ? self::SUCCESS : self::FAILURE;
        }

        $rows = array_map(
            static fn (array $p): array => [$p['method'], $p['pathA'], $p['actionA'], $p['pathB'], $p['actionB']],
            $pairs
        );
        $this->table(['Method', 'Path A', 'Action A', 'Path B', 'Action B'], $rows);
        $this->error(count($pairs) . ' ambiguous route pair(s): give one of each pair a different literal segment');
        return self::FAILURE;
    }

    /**
     * Builds every middleware of every route as a request would.
     *
     * @param array<string, array<string, array<string, mixed>>> $routes routes by method then name
     * @return list<array{0: string, 1: string, 2: string, 3: string}> method, path, middleware spec, error
     */
    public static function brokenMiddlewares(array $routes): array
    {
        $broken = [];
        foreach ($routes as $method => $routesForMethod) {
            foreach ($routesForMethod as $route) {
                foreach ($route['pipeline'] ?? [] as $spec) {
                    try {
                        Pipeline::resolve($spec);
                    } catch (\Throwable $e) {
                        $broken[] = [(string) $method, (string) $route['path'], is_string($spec) ? $spec : get_debug_type($spec), $e->getMessage()];
                    }
                }
            }
        }
        return $broken;
    }
}
