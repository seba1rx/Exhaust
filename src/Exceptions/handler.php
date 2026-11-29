<?php

declare(strict_types=1);

use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Request\Request;

/**
 * Global Throwable handler (register it with set_exception_handler('globalExceptionHandler')).
 *
 * App::run() answers its own errors, so this only sees what escapes it:
 * bootstrap, config, or code outside run(). It answers through
 * ErrorResponder, in the format the request negotiates (commands for
 * engeen.js, JSON, text or the HTML curtain). Without an app or a Request it
 * answers a bare 500.
 *
 * @param Throwable $t
 * @return void writes the error response
 */
function globalExceptionHandler(Throwable $t): void
{
    try {
        $request = app()->request ?? null;
    } catch (\Throwable) {
        $request = null;
    }

    if ($request instanceof Request) {
        ErrorResponder::respond($t, $request)->send(withBody: $request->getRequestMethod() !== 'HEAD');
        return;
    }

    ErrorResponder::withoutRequest($t, $_SERVER)->send();
}

/**
 * Writes a stack trace to the error log, one frame per line.
 *
 * @deprecated 1.2.0 the handler no longer uses it (ErrorResponder logs the trace with exception.show_trace); removed in 2.0
 * @param array<int, array<string, mixed>> $trace
 * @return void the frames go to error_log
 */
function globalExceptionHandlerLogTrace(array $trace): void
{
    foreach($trace as $frame){
        $trace_item = "";
        if(isset($frame['file'])) $trace_item .= $frame['file'] . " ";
        if(isset($frame['line'])) $trace_item .= $frame['line'] . " ";
        if(isset($frame['function'])) $trace_item .= $frame['function'] . " ";
        if(isset($frame['class'])) $trace_item .= $frame['class'] . " ";
        if(isset($frame['type'])) $trace_item .= $frame['type'] . " ";
        error_log($trace_item);
    }
    error_log("####################");
}
