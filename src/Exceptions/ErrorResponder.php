<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

use Exhaust\Contracts\ErrorRendererBlueprint;
use Exhaust\Exceptions\Renderers\CommandsErrorRenderer;
use Exhaust\Exceptions\Renderers\HtmlErrorRenderer;
use Exhaust\Exceptions\Renderers\JsonErrorRenderer;
use Exhaust\Exceptions\Renderers\TextErrorRenderer;
use Exhaust\Http\ContentNegotiator;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * Turns errors into Responses with the right status and format.
 *
 *   return ErrorResponder::respond($e, $request);        // status from the exception, format negotiated
 *   ErrorResponder::forStatus(404, $request);
 *   ErrorResponder::reportUsing(fn (\Throwable $e, Request $r) => Sentry\captureException($e));
 *   ErrorResponder::use(ResponseFormat::Html, new MyErrorPages());
 *
 * Every Response carries X-Request-Id. Server errors (>= 500) are reported:
 * by default one error_log line with request id, method, path, class,
 * message and location (plus the trace with exception.show_trace).
 * The format comes from ContentNegotiator; see the status table in the README.
 */
final class ErrorResponder
{
    /**
     * Custom renderers by ResponseFormat value
     * @var array<string, ErrorRendererBlueprint>
     */
    private static array $renderers = [];

    /**
     * Custom reporter, null for the error_log default
     * @var (\Closure(\Throwable, Request): void)|null
     */
    private static ?\Closure $reporter = null;

    /**
     * Answers an exception in the format the request negotiates.
     *
     * @param \Throwable $e HttpException keeps its status; anything else is a 500
     * @param Request $request
     * @param ErrorOptions|null $options null reads them from the app config
     * @return Response
     */
    public static function respond(\Throwable $e, Request $request, ?ErrorOptions $options = null): Response
    {
        $options ??= ErrorOptions::fromConfig(self::config());
        return self::respondAs($e, $request, ContentNegotiator::for($request, $options->headless), $options);
    }

    /**
     * Answers an exception in a given format (adapters that predate negotiation).
     *
     * @internal used by ExceptionRenderer and InteractsWithHttp; apps should use respond()
     * @param \Throwable $e
     * @param Request $request
     * @param ResponseFormat $format
     * @param ErrorOptions|null $options null reads them from the app config
     * @return Response
     */
    public static function respondAs(\Throwable $e, Request $request, ResponseFormat $format, ?ErrorOptions $options = null): Response
    {
        $options ??= ErrorOptions::fromConfig(self::config());
        $error = HttpError::fromThrowable($e, $request->id(), $options, $format);
        if ($error->status >= 500) {
            self::report($e, $request, $options);
        }
        return self::render($error, $request, $format, $options);
    }

    /**
     * Answers a bare status (no exception), e.g. 404 for an ignored path.
     * Never reported, whatever the status (a planned 503 is not an error).
     *
     * @param int $status
     * @param Request $request
     * @param string|null $message client-safe message, defaults to the reason phrase
     * @param array<string, string> $headers
     * @param ErrorOptions|null $options null reads them from the app config
     * @return Response
     */
    public static function forStatus(int $status, Request $request, ?string $message = null, array $headers = [], ?ErrorOptions $options = null): Response
    {
        $options ??= ErrorOptions::fromConfig(self::config());
        $format = ContentNegotiator::for($request, $options->headless);
        return self::render(HttpError::forStatus($status, $request->id(), $message, $headers), $request, $format, $options);
    }

    /**
     * Answers an error that happened before the app could build its Request
     * (bootstrap, config): always a 500 without details.
     *
     * @param \Throwable $e
     * @param array<string, mixed> $server $_SERVER
     * @return Response JSON commands for X-Requested-With, JSON for Accept json, minimal HTML otherwise
     */
    public static function withoutRequest(\Throwable $e, array $server): Response
    {
        $request = self::requestFrom($server);
        $options = new ErrorOptions();
        self::report($e, $request, $options);

        $error = HttpError::forStatus(500, $request->id());
        $format = match (true) {
            $request->isAsync() => ResponseFormat::Commands,
            $request->wantsJson() => ResponseFormat::Json,
            default => ResponseFormat::Html,
        };
        if ($format === ResponseFormat::Html) {
            return Response::html(HtmlErrorRenderer::minimal(500), 500)->header('X-Request-Id', $request->id());
        }
        return self::render($error, $request, $format, $options);
    }

    /**
     * Replaces the renderer of a format.
     *
     * @param ResponseFormat $format
     * @param ErrorRendererBlueprint|null $renderer null restores the built-in one
     * @return void the format renders with $renderer from now on
     */
    public static function use(ResponseFormat $format, ?ErrorRendererBlueprint $renderer): void
    {
        if ($renderer === null) {
            unset(self::$renderers[$format->value]);
            return;
        }
        self::$renderers[$format->value] = $renderer;
    }

    /**
     * Replaces the reporting of server errors (Sentry, a PSR-3 logger...).
     *
     * @param (callable(\Throwable, Request): void)|null $reporter null restores the error_log default
     * @return void errors >= 500 go to $reporter from now on
     */
    public static function reportUsing(?callable $reporter): void
    {
        self::$reporter = $reporter === null ? null : \Closure::fromCallable($reporter);
    }

    /**
     * Restores the built-in renderers and reporter (tests).
     *
     * @return void the defaults are back
     */
    public static function reset(): void
    {
        self::$renderers = [];
        self::$reporter = null;
    }

    /**
     * Renders an error, falling back to plain text when the renderer itself fails.
     *
     * @param HttpError $error
     * @param Request $request
     * @param ResponseFormat $format
     * @param ErrorOptions $options
     * @return Response with X-Request-Id
     */
    private static function render(HttpError $error, Request $request, ResponseFormat $format, ErrorOptions $options): Response
    {
        try {
            $response = self::renderer($format, $options)->render($error, $request);
        } catch (\Throwable $e) {
            // a broken curtain or custom renderer must not hide the original error
            self::report($e, $request, $options);
            $response = (new TextErrorRenderer())->render($error, $request);
        }
        return $response->header('X-Request-Id', $error->requestId);
    }

    /**
     * Returns the renderer of a format.
     *
     * @param ResponseFormat $format
     * @param ErrorOptions $options
     * @return ErrorRendererBlueprint the custom one, or the built-in one
     */
    private static function renderer(ResponseFormat $format, ErrorOptions $options): ErrorRendererBlueprint
    {
        return self::$renderers[$format->value] ?? match ($format) {
            ResponseFormat::Json => new JsonErrorRenderer(),
            ResponseFormat::Text => new TextErrorRenderer(),
            ResponseFormat::Commands => new CommandsErrorRenderer($options),
            ResponseFormat::Html => new HtmlErrorRenderer($options),
        };
    }

    /**
     * Reports a server error.
     *
     * @param \Throwable $e
     * @param Request $request
     * @param ErrorOptions $options
     * @return void the error is handed to the reporter (or error_log); a failing reporter falls back to error_log
     */
    private static function report(\Throwable $e, Request $request, ErrorOptions $options): void
    {
        if (self::$reporter !== null) {
            try {
                (self::$reporter)($e, $request);
                return;
            } catch (\Throwable $failure) {
                error_log('Error reporter failed: ' . $failure::class . ': ' . $failure->getMessage());
            }
        }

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
        if ($options->showTrace) {
            error_log($e->getTraceAsString());
        }
    }

    /**
     * Builds a Request from server params, tolerating incomplete or broken ones.
     *
     * @param array<string, mixed> $server
     * @return Request
     */
    private static function requestFrom(array $server): Request
    {
        try {
            // create() fills what a CLI or broken bootstrap may lack (host, port, method)
            return Request::create((string) ($server['REQUEST_METHOD'] ?? 'GET'), '/', [], '', $server);
        } catch (\Throwable) {
            return Request::create('GET', '/');
        }
    }

    /**
     * Returns the app configuration when the app is bootstrapped.
     *
     * @return object|null
     */
    private static function config(): ?object
    {
        $conf = config();
        return is_object($conf) ? $conf : null;
    }
}
