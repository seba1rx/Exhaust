<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

use Exhaust\Response\Response;

/**
 * NotFound controller that keeps the 1.1 status 200 by returning a Response.
 */
final class NotFoundResponseController
{
    /**
     * @return Response commands with status 200
     */
    public function __invoke(): Response
    {
        return Response::json(['html' => ['main' => '<p>Gone</p>']], 200);
    }
}
