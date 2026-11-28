<?php

use Exhaust\Exceptions\ExceptionRenderer;
use Exhaust\Exceptions\HttpException;
use Exhaust\Support\Paths;

/**
 * This is the global function that handles all exception caught or uncaught in a try catch code block.
 *
 * By using Throwable it is possible to handle exceptions and error in the same way.
 *
 * - api/raw routes (and JSON clients with no SPA route) get a JSON/text error
 *   with the right status, see ExceptionRenderer.
 * - XHR requests get Commands (log + dialog) for engeen.js.
 * - Navigation requests get the app's resources/html_curtains/500.html.
 *
 * @param Throwable $t
 * @return void writes the error response
 */
function globalExceptionHandler(Throwable $t): void
{
    try {
        $conf = app()->conf;
        $request = app()->request ?? null;
    } catch (\Throwable) {
        http_response_code(500);
        error_log($t->getFile() . '# ' . $t->getLine() . ' ' . $t->getMessage());
        $isXhr = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        header($isXhr ? 'Content-Type: application/json; charset=utf-8' : 'Content-Type: text/html; charset=UTF-8');
        echo $isXhr ? json_encode(['error' => 'Internal Server Error']) : '<h1>500 Internal Server Error</h1>';
        return;
    }

    $debug = (bool) ($conf->debug->backend ?? false);
    $showTrace = (bool) ($conf->exception->show_trace ?? false);

    if ($request instanceof \Exhaust\Request\Request
        && ($request->isApiRoute() || ($request->route === null && $request->wantsJson() && !$request->isAsync()))) {
        ExceptionRenderer::render($t, $request, $debug, $showTrace)->send();
        return;
    }

    http_response_code(response_code: $t instanceof HttpException ? $t->getStatus() : 500);

    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        // XHR request

        $response = [];
        $throwable = [
            'msg' => $t->getMessage(),
            'file' => $t->getFile(),
            'line' => $t->getLine(),
        ];
        $trace = $t->getTrace();

        if($showTrace){
            $throwable["trace"] = $trace;
        }

        $msg = "An error occured during the execution of the application";

        $response = [
            "log" => [
                "error" => $msg,
            ],
            "dialog" => [
                "error" => [
                    "title" => $msg,
                    "text" => "Contact the system manager or try again",
                ],
            ],
        ];

        if($debug){
            $response['log']['debug'] = $throwable;
        }

        if(($conf->exception->show_detail ?? false) || $t instanceof HttpException){
            $response['dialog']['error']['text'] = $t->getMessage();
        }

        error_log($t->getFile() ."# ". $t->getLine() . " " .  $t->getMessage());
        if($showTrace){
            globalExceptionHandlerLogTrace($trace);
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_INVALID_UTF8_IGNORE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }else{
        // HTTP request

        error_log($t->getFile() ."# ". $t->getLine() . " " .  $t->getMessage());
        if($showTrace){
            globalExceptionHandlerLogTrace($t->getTrace());
        }

        header('Content-Type: text/html; charset=UTF-8');
        // the curtain lives in the consuming app; older apps used the misspelled "html_courtains"
        foreach (['resources/html_curtains/500.html', 'resources/html_courtains/500.html'] as $curtain) {
            if (is_file(Paths::base($curtain))) {
                require Paths::base($curtain);
                return;
            }
        }
        echo '<h1>500 Internal Server Error</h1>';
    }
}

/**
 * Writes a stack trace to the error log, one frame per line.
 *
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
