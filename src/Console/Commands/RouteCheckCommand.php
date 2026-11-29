<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;

/**
 * route:check — lists the ambiguous route pairs of config/routes.php (exit 1 when there are any).
 *
 * Meant for CI: in production App skips the check at runtime.
 */
final class RouteCheckCommand extends Command
{
    public string $signature = 'route:check';
    public string $description = 'Fails when two routes are ambiguous (run it in CI)';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $pairs = (new Router(require Paths::config('routes.php'), checkAmbiguity: false))->ambiguities();
        if ($pairs === []) {
            $this->info('No ambiguous routes');
            return self::SUCCESS;
        }

        $rows = array_map(
            static fn (array $p): array => [$p['method'], $p['pathA'], $p['actionA'], $p['pathB'], $p['actionB']],
            $pairs
        );
        $this->table(['Method', 'Path A', 'Action A', 'Path B', 'Action B'], $rows);
        $this->error(count($pairs) . ' ambiguous route pair(s): give one of each pair a different literal segment');
        return self::FAILURE;
    }
}
