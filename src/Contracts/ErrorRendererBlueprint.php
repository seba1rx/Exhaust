<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

use Exhaust\Exceptions\HttpError;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * Turns an HttpError into the Response of one format.
 *
 * Register a custom one with ErrorResponder::use(ResponseFormat::Html, new MyRenderer()).
 */
interface ErrorRendererBlueprint
{
    /**
     * Builds the error Response.
     *
     * @param HttpError $error status, client-safe message, headers and details
     * @param Request $request the request being answered
     * @return Response with $error->status and $error->headers
     */
    public function render(HttpError $error, Request $request): Response;
}
