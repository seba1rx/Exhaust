<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

use \Exception;
use Exhaust\Request\Request;

/**
 * Error of the app or framework logic (misconfiguration, missing template engine...).
 *
 * Not an HttpException: it answers a 500 whose message is only shown with debug
 * (or exception.show_detail on SPA requests).
 */
final class LogicException extends Exception
{
    /**
     * Sends the error answer of an exception (log + dialog commands for engeen.js).
     *
     * @deprecated 1.2.0 App::run() and the global handler answer errors through ErrorResponder; removed in 2.0
     * @param \Exhaust\Exceptions\LogicException $e
     * @param object $conf app configuration (debug, exception.show_detail/show_trace/dialog)
     * @return void the error response is written to the output
     */
    public function __invoke(LogicException $e, object $conf): void
    {
        ErrorResponder::respond($e, self::currentRequest(), ErrorOptions::fromConfig($conf))->send();
    }

    /**
     * Returns the request being answered.
     *
     * @return Request app()->request, or an async request so the answer keeps the 1.1 commands shape
     */
    private static function currentRequest(): Request
    {
        try {
            $request = function_exists('app') ? app()->request : null;
        } catch (\Throwable) {
            $request = null;
        }
        return $request instanceof Request ? $request : Request::create('GET', '/', ['X-Requested-With' => 'xmlhttprequest']);
    }
}
