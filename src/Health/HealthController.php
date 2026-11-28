<?php

declare(strict_types=1);

namespace Exhaust\Health;

use Exhaust\Response\Response;

/**
 * Controller behind the built-in /health and /ready routes.
 */
final class HealthController
{
    /**
     * Liveness probe: answers as long as PHP runs, without touching dependencies.
     *
     * @return Response 200 {"status":"ok","time":"..."}
     */
    public function live(): Response
    {
        return Response::json([
            'status' => 'ok',
            'time' => (new \DateTimeImmutable())->format(DATE_ATOM),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Readiness probe: runs the registered checks.
     *
     * @return Response 200 when all checks pass, 503 otherwise
     */
    public function ready(): Response
    {
        $result = Health::run();

        return Response::json([
            'status' => $result['ok'] ? 'ok' : 'fail',
            'checks' => $result['checks'],
        ], $result['ok'] ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
