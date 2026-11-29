<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 429 Too Many Requests: the client hit a rate limit.
 */
class TooManyRequestsHttpException extends HttpException
{
    /**
     * @param int|null $retryAfter seconds until the client may retry (Retry-After header), null to omit it
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param array<string, string> $headers extra headers (e.g. X-RateLimit-*)
     * @param \Throwable|null $previous
     */
    public function __construct(?int $retryAfter = null, string $message = '', array $headers = [], ?\Throwable $previous = null)
    {
        $retry = $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter];
        parent::__construct(429, $message, $retry + $headers, [], $previous);
    }
}
