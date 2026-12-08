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
 *   ErrorResponder::addReporter(fn (\Throwable $e, Request $r, array $context) => Sentry\captureException($e));
 *   ErrorResponder::dontReport(MyExpectedException::class);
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
     * Reporters that run for every reported error, in registration order
     * @var array<int, \Closure(\Throwable, Request, array<string, mixed>): void>
     */
    private static array $reporters = [];

    /**
     * Whether the error_log reporter runs (on unless turned off explicitly)
     * @var bool
     */
    private static bool $defaultReporter = true;

    /**
     * Exception classes that are never reported
     * @var array<int, class-string<\Throwable>>
     */
    private static array $dontReport = [];

    /**
     * Builds extra context for the reporters (user id, tenant...)
     * @var (\Closure(): array<string, mixed>)|null
     */
    private static ?\Closure $context = null;

    /**
     * Whether the "own exception handler without reporters" warning was logged
     * @var bool
     */
    private static bool $warnedAboutHandler = false;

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
            $request->isApiPath() => ResponseFormat::Json,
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
     * Adds a reporter for server errors (Sentry, a PSR-3 logger, the app's own log).
     *
     * Reporters add up: each one runs, after the error_log default. A failing reporter is
     * logged and does not stop the others.
     *
     * @param callable(\Throwable, Request, array<string, mixed>): void $reporter receives the error, the request and the context
     * @return void every reported error reaches $reporter from now on
     */
    public static function addReporter(callable $reporter): void
    {
        self::$reporters[] = \Closure::fromCallable($reporter);
    }

    /**
     * Never reports these exception classes (or their subclasses).
     *
     * @param class-string<\Throwable> ...$classes
     * @return void they are still rendered, only reporting is skipped
     */
    public static function dontReport(string ...$classes): void
    {
        self::$dontReport = array_values(array_unique([...self::$dontReport, ...$classes]));
    }

    /**
     * Turns off the error_log reporter (when another reporter already covers it).
     *
     * @return void only the added reporters run from now on
     */
    public static function withoutDefaultReporter(): void
    {
        self::$defaultReporter = false;
    }

    /**
     * Sets a callback that adds context to every report (user, tenant...). Keep it free of
     * payloads and secrets.
     *
     * @param (callable(): array<string, mixed>)|null $context null removes it
     * @return void reporters receive this context from now on
     */
    public static function withContext(?callable $context): void
    {
        self::$context = $context === null ? null : \Closure::fromCallable($context);
    }

    /**
     * Replaces ALL reporting with one reporter, including the error_log default.
     *
     * @deprecated since 1.3, use addReporter() (and withoutDefaultReporter() if the
     *             error_log line is not wanted): reporters registered later no longer
     *             replace each other.
     * @param (callable(\Throwable, Request): void)|null $reporter null restores the error_log default
     * @return void errors >= 500 go only to $reporter from now on
     */
    public static function reportUsing(?callable $reporter): void
    {
        self::$reporters = $reporter === null ? [] : [\Closure::fromCallable($reporter)];
        self::$defaultReporter = $reporter === null;
    }

    /**
     * Reports an error through the default reporter and every added one.
     *
     * Called for every server error the framework answers; call it yourself for errors
     * you catch and handle (e.g. in a console command or a job).
     *
     * @param \Throwable $e
     * @param Request|null $request null outside HTTP (a synthetic request is used)
     * @param ErrorOptions|null $options defaults to the configuration
     * @return void the error is logged and handed to the reporters, unless dontReport() excludes it
     */
    public static function report(\Throwable $e, ?Request $request = null, ?ErrorOptions $options = null): void
    {
        foreach (self::$dontReport as $class) {
            if ($e instanceof $class) {
                return;
            }
        }
        $request ??= Request::create(PHP_SAPI === 'cli' ? 'CLI' : 'GET', '/');
        $options ??= ErrorOptions::fromConfig(self::config());
        $context = self::contextFor($request);

        if (self::$defaultReporter) {
            error_log(sprintf(
                '[%s] %s %s → %s at %s:%d%s',
                $request->id(),
                $request->getRequestMethod(),
                (string) $request->uri->path,
                SafeMessage::of($e),
                $e->getFile(),
                $e->getLine(),
                $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            ));
            if ($options->showTrace) {
                error_log(Trace::of($e));
            }
        }

        foreach (self::$reporters as $reporter) {
            try {
                $reporter($e, $request, $context);
            } catch (\Throwable $failure) {
                error_log('Error reporter failed: ' . SafeMessage::of($failure));
            }
        }
    }

    /**
     * Turns PHP warnings and notices into ErrorException, so they go through the same
     * reporting and error response as exceptions.
     *
     * Errors silenced with @ (or outside error_reporting()) are left alone. Deprecations
     * are not converted: they are logged once per message. The previous handler keeps
     * receiving what this one does not handle.
     *
     * @param int $levels levels to convert (defaults to warnings, notices and user errors)
     * @return void the handler is installed for the rest of the process
     */
    public static function convertPhpErrors(int $levels = E_WARNING | E_NOTICE | E_USER_ERROR | E_USER_WARNING | E_USER_NOTICE): void
    {
        $seen = [];
        $previous = null;
        $previous = set_error_handler(static function (int $no, string $message, string $file = '', int $line = 0) use ($levels, &$seen, &$previous): bool {
            if ((error_reporting() & $no) === 0) {
                return false;
            }
            if ($no & (E_DEPRECATED | E_USER_DEPRECATED)) {
                $key = $message . '@' . $file . ':' . $line;
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    error_log("Deprecated: {$message} in {$file}:{$line}");
                }
                return true;
            }
            if ($no & $levels) {
                throw new \ErrorException($message, 0, $no, $file, $line);
            }
            return is_callable($previous) ? (bool) $previous($no, $message, $file, $line) : false;
        });
    }

    /**
     * Logs once per process when the app installed its own exception handler but has no
     * reporter: since 1.2 errors answered by App::run() never reach that handler.
     *
     * @return void at most one error_log line
     */
    public static function warnIfHandlerIsBypassed(): void
    {
        if (self::$warnedAboutHandler || self::$reporters !== []) {
            return;
        }
        $current = set_exception_handler(null);
        set_exception_handler($current);
        if ($current !== null && $current !== 'globalExceptionHandler') {
            self::$warnedAboutHandler = true;
            error_log('Exhaust: the app set its own exception handler, but errors answered by App::run() do not reach it. Register it with ErrorResponder::addReporter().');
        }
    }

    /**
     * Restores the built-in renderers and reporter (tests).
     *
     * @return void the defaults are back
     */
    public static function reset(): void
    {
        self::$renderers = [];
        self::$reporters = [];
        self::$defaultReporter = true;
        self::$dontReport = [];
        self::$context = null;
        self::$warnedAboutHandler = false;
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
     * Runs the context callback, never letting it break the report.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    private static function contextFor(Request $request): array
    {
        if (self::$context === null) {
            return [];
        }
        try {
            $context = (self::$context)();
            return is_array($context) ? $context : [];
        } catch (\Throwable $e) {
            return ['context_error' => SafeMessage::of($e)];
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
