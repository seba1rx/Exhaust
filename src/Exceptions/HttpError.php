<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

use Exhaust\Http\ResponseFormat;

/**
 * An error ready to be rendered: status, client-safe message and extras.
 *
 * Built by ErrorResponder and handed to an ErrorRendererBlueprint.
 */
final readonly class HttpError
{
    /**
     * @param int $status HTTP status code
     * @param string $message message safe to show to the client
     * @param array<string, string> $headers response headers (Allow, Retry-After, WWW-Authenticate...)
     * @param array<string, mixed> $details extra fields of the JSON error body
     * @param array{class: string, file: string, line: int, trace?: array<int, string>}|null $debug exception data, only in debug
     * @param string $requestId correlation id of the request
     * @param \Throwable|null $exception the original exception, for custom renderers
     */
    public function __construct(
        public int $status,
        public string $message,
        public array $headers,
        public array $details,
        public ?array $debug,
        public string $requestId,
        public ?\Throwable $exception,
    ) {
    }

    /**
     * Builds the error for an exception.
     *
     * HttpException keeps its status, message, headers and details (they were
     * written for the client). Anything else is a 500 whose message is only
     * shown with debug, or with show_detail on SPA formats (Commands/Html):
     * api clients never get internal messages because of show_detail.
     *
     * @param \Throwable $e
     * @param string $requestId
     * @param ErrorOptions $options
     * @param ResponseFormat $format the format it will be rendered in
     * @return self
     */
    public static function fromThrowable(\Throwable $e, string $requestId, ErrorOptions $options, ResponseFormat $format): self
    {
        if ($e instanceof HttpException) {
            $details = $e->getErrorCode() === null ? $e->getDetails() : ['error_code' => $e->getErrorCode()] + $e->getDetails();
            return new self($e->getStatus(), $e->getMessage(), $e->getHeaders(), $details, null, $requestId, $e);
        }

        $spa = $format === ResponseFormat::Commands || $format === ResponseFormat::Html;
        $reveal = $options->debug || ($spa && $options->showDetail);
        $message = $reveal && $e->getMessage() !== '' ? $e->getMessage() : HttpException::reason(500);

        return new self(500, $message, [], [], $options->debug ? self::debugData($e, $options->showTrace) : null, $requestId, $e);
    }

    /**
     * Builds an error that has no exception behind it (404 of an ignored path, 503...).
     *
     * @param int $status
     * @param string $requestId
     * @param string|null $message defaults to the reason phrase
     * @param array<string, string> $headers
     * @return self
     */
    public static function forStatus(int $status, string $requestId, ?string $message = null, array $headers = []): self
    {
        return new self($status, $message ?? HttpException::reason($status), $headers, [], null, $requestId, null);
    }

    /**
     * Collects the exception data shown in debug.
     *
     * @param \Throwable $e
     * @param bool $withTrace
     * @return array{class: string, file: string, line: int, trace?: array<int, string>}
     */
    private static function debugData(\Throwable $e, bool $withTrace): array
    {
        $data = ['class' => $e::class, 'file' => $e->getFile(), 'line' => $e->getLine()];
        if ($withTrace) {
            $data['trace'] = explode("\n", Trace::of($e));
        }
        return $data;
    }
}
