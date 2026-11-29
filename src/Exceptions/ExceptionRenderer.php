<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * Turns a Throwable into a Response for api/raw routes.
 *
 * api → {"error": "...", "code": 422, "request_id": "..."} with the right status.
 * raw → "422 Unprocessable Entity" as text/plain.
 *
 * Only HttpException messages reach the client; other errors become a
 * generic 500 unless $debug is on, so internals are not leaked in production.
 *
 * Kept for 1.1 callers: it always answers JSON (or text for raw routes),
 * whatever the request. New code should use ErrorResponder::respond(), which
 * negotiates the format.
 */
final class ExceptionRenderer
{
    /**
     * Builds the error Response.
     *
     * @param \Throwable $e
     * @param Request $request the current request (for the route type and request id)
     * @param bool $debug include exception class/file/line (and trace when $trace) in the body
     * @param bool $trace include the stack trace when $debug is on
     * @return Response
     */
    public static function render(\Throwable $e, Request $request, bool $debug = false, bool $trace = false): Response
    {
        $format = $request->routeType() === 'raw' && !$request->wantsJson() ? ResponseFormat::Text : ResponseFormat::Json;
        return ErrorResponder::respondAs($e, $request, $format, new ErrorOptions(debug: $debug, showTrace: $trace));
    }
}
