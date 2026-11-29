<?php

declare(strict_types=1);

namespace Exhaust\Exceptions\Renderers;

use Exhaust\Contracts\ErrorRendererBlueprint;
use Exhaust\Exceptions\HttpError;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * {"error": "...", "code": 422, "request_id": "...", ...details} for api routes and JSON clients.
 *
 * In debug the exception class/file/line (and trace) go under "exception".
 */
final class JsonErrorRenderer implements ErrorRendererBlueprint
{
    /**
     * {@inheritDoc}
     */
    public function render(HttpError $error, Request $request): Response
    {
        $details = $error->details;
        if ($error->debug !== null) {
            $details['exception'] = $error->debug;
        }

        // exception messages may carry invalid UTF-8; the error must still be readable
        return Response::error($error->status, $error->message, $details, $error->requestId, JSON_INVALID_UTF8_SUBSTITUTE)->withHeaders($error->headers);
    }
}
