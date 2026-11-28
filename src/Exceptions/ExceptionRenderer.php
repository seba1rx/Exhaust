<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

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
        $isHttp = $e instanceof HttpException;
        $status = $isHttp ? $e->getStatus() : 500;
        $message = $isHttp ? $e->getMessage() : ($debug ? $e->getMessage() : HttpException::reason(500));

        if ($status >= 500) {
            self::log($e, $request);
        }

        if ($request->routeType() === 'raw' && !$request->wantsJson()) {
            $response = Response::text($status . ' ' . $message, $status);
        } else {
            $details = $isHttp ? $e->getDetails() : [];
            if ($debug && !$isHttp) {
                $details['exception'] = [
                    'class' => $e::class,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ];
                if ($trace) {
                    $details['exception']['trace'] = explode("\n", $e->getTraceAsString());
                }
            }
            $response = Response::error($status, $message, $details, $request->id());
        }

        if ($isHttp) {
            $response->withHeaders($e->getHeaders());
        }

        return $response->header('X-Request-Id', $request->id());
    }

    /**
     * Writes a server error to the PHP error log with the request id.
     *
     * @param \Throwable $e
     * @param Request $request
     * @return void the line goes to error_log
     */
    private static function log(\Throwable $e, Request $request): void
    {
        error_log(sprintf(
            '[%s] %s %s → %s: %s at %s:%d',
            $request->id(),
            $request->getRequestMethod(),
            (string) $request->uri->path,
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }
}
