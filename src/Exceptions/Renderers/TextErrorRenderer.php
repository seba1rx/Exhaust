<?php

declare(strict_types=1);

namespace Exhaust\Exceptions\Renderers;

use Exhaust\Contracts\ErrorRendererBlueprint;
use Exhaust\Exceptions\HttpError;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * "404 Not Found" as text/plain, for raw routes and clients like curl.
 */
final class TextErrorRenderer implements ErrorRendererBlueprint
{
    /**
     * {@inheritDoc}
     */
    public function render(HttpError $error, Request $request): Response
    {
        return Response::text($error->status . ' ' . $error->message, $error->status)->withHeaders($error->headers);
    }
}
