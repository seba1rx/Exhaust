<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 400 Bad Request: the request is malformed.
 */
class BadRequestHttpException extends HttpException
{
    /**
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param array<string, mixed> $details extra fields of the JSON error body
     * @param \Throwable|null $previous
     */
    public function __construct(string $message = '', array $details = [], ?\Throwable $previous = null)
    {
        parent::__construct(400, $message, [], $details, $previous);
    }
}
