<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * An exception that maps to a specific HTTP status.
 *
 * Throw it from controllers or middlewares (e.g. 401 on a bad signature,
 * 422 on invalid data). The exception handler turns it into a response with
 * that status; on api/raw routes the message is shown to the client, since
 * it was written for it.
 */
class HttpException extends \RuntimeException
{
    /**
     * @param int $status HTTP status code (4xx/5xx)
     * @param string $message message safe to show to the client
     * @param array<string, string> $headers extra response headers (e.g. Retry-After)
     * @param array<string, mixed> $details extra fields added to the JSON error body (e.g. validation errors)
     * @param \Throwable|null $previous
     */
    public function __construct(
        private readonly int $status,
        string $message = '',
        private readonly array $headers = [],
        private readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : self::reason($status), $status, $previous);
    }

    /**
     * Stable machine code of the cause, besides the status
     * @var string|null
     */
    private ?string $errorCode = null;

    /**
     * Sets a stable code of the cause, sent as "error_code" in the JSON and commands answers,
     * so clients decide without parsing the message.
     *
     *   throw (new ForbiddenHttpException('Not in your plan'))->withErrorCode('feature_not_in_plan');
     *
     * @param string $errorCode e.g. 'idempotency_key_reused'
     * @return static this exception
     */
    public function withErrorCode(string $errorCode): static
    {
        $this->errorCode = $errorCode;
        return $this;
    }

    /**
     * Returns the machine code of the cause.
     *
     * @return string|null null when none was set
     */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * Returns the HTTP status code.
     *
     * @return int
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * Returns the extra response headers.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Returns the extra fields for the JSON error body.
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }

    /**
     * Returns the standard reason phrase of a status code.
     *
     * @param int $status
     * @return string e.g. 'Not Found' for 404, 'Error' for unknown codes
     */
    public static function reason(int $status): string
    {
        return match ($status) {
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            204 => 'No Content',
            301 => 'Moved Permanently',
            302 => 'Found',
            304 => 'Not Modified',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            406 => 'Not Acceptable',
            408 => 'Request Timeout',
            409 => 'Conflict',
            410 => 'Gone',
            412 => 'Precondition Failed',
            413 => 'Payload Too Large',
            415 => 'Unsupported Media Type',
            419 => 'Page Expired',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            default => 'Error',
        };
    }
}
