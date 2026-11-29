<?php

declare(strict_types=1);

namespace Exhaust\Routing;

/**
 * Thrown when the route file has routes the router can not tell apart.
 *
 * The message names the first pair by method, path and action (unnamed
 * routes get a random name per request, so names are not useful here);
 * pairs() returns all of them. `php bin/engeen route:check` prints the full list.
 */
final class AmbiguousRoutesException extends \LogicException
{
    /**
     * @param array<int, array{method: string, a: string, b: string, pathA: string, pathB: string, actionA: string, actionB: string}> $pairs output of AmbiguityDetector::find(), not empty
     */
    public function __construct(private readonly array $pairs)
    {
        parent::__construct(self::describe($pairs));
    }

    /**
     * Returns every ambiguous pair.
     *
     * @return array<int, array{method: string, a: string, b: string, pathA: string, pathB: string, actionA: string, actionB: string}>
     */
    public function pairs(): array
    {
        return $this->pairs;
    }

    /**
     * Builds the message from the first pair.
     *
     * @param array<int, array{method: string, pathA: string, pathB: string, actionA: string, actionB: string}> $pairs
     * @return string
     */
    private static function describe(array $pairs): string
    {
        $first = $pairs[0] ?? null;
        if ($first === null) {
            return 'Rutas ambiguas';
        }

        $more = count($pairs) > 1 ? ' (+' . (count($pairs) - 1) . ' más)' : '';
        return sprintf(
            "Rutas ambiguas (método %s): '%s' (%s) y '%s' (%s) tienen la misma cantidad de segmentos y de literales y aceptan las mismas URLs%s. Ejecuta 'php bin/engeen route:check' para ver todos los pares",
            $first['method'],
            $first['pathA'],
            $first['actionA'],
            $first['pathB'],
            $first['actionB'],
            $more
        );
    }
}
