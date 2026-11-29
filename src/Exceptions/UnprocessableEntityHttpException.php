<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 422 Unprocessable Entity: the data is well formed but not valid.
 */
class UnprocessableEntityHttpException extends HttpException
{
    /**
     * @param array<string, mixed> $errors validation errors, sent as the "errors" field of the JSON error body
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param \Throwable|null $previous
     */
    public function __construct(array $errors = [], string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct(422, $message, [], ['errors' => $errors], $previous);
    }
}
