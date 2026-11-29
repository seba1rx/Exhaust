<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 503 Service Unavailable: the app is down for maintenance or overloaded.
 */
class ServiceUnavailableHttpException extends HttpException
{
    /**
     * @param int|null $retryAfter seconds until the client may retry (Retry-After header), null to omit it
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param \Throwable|null $previous
     */
    public function __construct(?int $retryAfter = null, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct(503, $message, $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter], [], $previous);
    }
}
