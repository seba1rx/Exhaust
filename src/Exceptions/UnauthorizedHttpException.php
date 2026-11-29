<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 401 Unauthorized: the client did not authenticate, or its credentials are not valid.
 */
class UnauthorizedHttpException extends HttpException
{
    /**
     * @param string|null $challenge WWW-Authenticate value (e.g. 'Bearer'), null to send none
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param array<string, mixed> $details extra fields of the JSON error body
     * @param \Throwable|null $previous
     */
    public function __construct(?string $challenge = null, string $message = '', array $details = [], ?\Throwable $previous = null)
    {
        parent::__construct(401, $message, $challenge === null ? [] : ['WWW-Authenticate' => $challenge], $details, $previous);
    }
}
