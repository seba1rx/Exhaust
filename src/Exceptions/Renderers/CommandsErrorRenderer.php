<?php

declare(strict_types=1);

namespace Exhaust\Exceptions\Renderers;

use Exhaust\Contracts\ErrorRendererBlueprint;
use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\HttpError;
use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * Engeen commands for async SPA requests, plus the JSON error fields:
 *
 *   {"log": {"error": {"text": "404 Not Found"}},
 *    "dialog": {"error": {"title": "Not Found", "text": "Not Found"}},
 *    "error": "Not Found", "code": 404, "request_id": "..."}
 *
 * engeen.js runs log + dialog, so the screen never freezes on an error;
 * error/code/request_id let other clients (jQuery .fail()) read it too.
 * In debug, log.debug carries the exception class and its location.
 */
final class CommandsErrorRenderer implements ErrorRendererBlueprint
{
    /**
     * @param ErrorOptions $options source of the dialog title and text
     */
    public function __construct(private readonly ErrorOptions $options = new ErrorOptions())
    {
    }

    /**
     * {@inheritDoc}
     */
    public function render(HttpError $error, Request $request): Response
    {
        $log = ['error' => ['text' => $error->status . ' ' . $error->message]];
        if ($error->debug !== null) {
            $details = ['message' => $error->exception?->getMessage()] + $error->debug;
            $log['debug'] = ['text' => $error->debug['class'], 'details' => $details];
        }

        $body = [
            'log' => $log,
            'dialog' => ['error' => [
                'title' => $this->interpolate($this->options->dialogTitle, $error),
                'text' => $this->interpolate($this->dialogText($error), $error),
            ]],
            'error' => $error->message,
            'code' => $error->status,
            'request_id' => $error->requestId,
        ];
        if (isset($error->details['error_code'])) {
            $body['error_code'] = $error->details['error_code'];
        }
        // an expired CSRF token is fixed by loading the page again
        if ($error->status === 419) {
            $body['dialog']['error']['buttons'] = ['confirm' => ['text' => 'Reload', 'callback' => 'location.reload()']];
        }

        // exception messages may carry invalid UTF-8; the dialog must still show
        return Response::json($body, $error->status, [], JSON_INVALID_UTF8_SUBSTITUTE)->withHeaders($error->headers);
    }

    /**
     * Picks the dialog text template.
     *
     * @param HttpError $error
     * @return string the configured text, or '{message}' unless the 5xx message is the hidden generic one
     */
    private function dialogText(HttpError $error): string
    {
        if ($this->options->dialogText !== null) {
            return $this->options->dialogText;
        }
        $hidden = $error->status >= 500 && $error->message === HttpException::reason($error->status);
        return $hidden ? ErrorOptions::GENERIC_DIALOG_TEXT : '{message}';
    }

    /**
     * Replaces {status}, {reason} and {message}.
     *
     * @param string $template
     * @param HttpError $error
     * @return string never blank, so the dialog passes Commands::validateCommands()
     */
    private function interpolate(string $template, HttpError $error): string
    {
        $text = strtr($template, [
            '{status}' => (string) $error->status,
            '{reason}' => HttpException::reason($error->status),
            '{message}' => $error->message,
        ]);
        return trim($text) === '' ? HttpException::reason($error->status) : $text;
    }
}
