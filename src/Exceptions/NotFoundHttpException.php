<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 404 Not Found: nothing answers this path.
 */
class NotFoundHttpException extends HttpException
{
    /**
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param array<string, mixed> $details extra fields of the JSON error body
     * @param \Throwable|null $previous
     */
    public function __construct(string $message = '', array $details = [], ?\Throwable $previous = null)
    {
        parent::__construct(404, $message, [], $details, $previous);
    }
}
