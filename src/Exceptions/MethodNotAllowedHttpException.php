<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * 405 Method Not Allowed: the path exists with other methods (sent in the Allow header).
 */
class MethodNotAllowedHttpException extends HttpException
{
    /**
     * @param array<int, string> $allowed methods that do answer the path, e.g. ['GET', 'POST']
     * @param string $message message safe to show to the client (defaults to the reason phrase)
     * @param \Throwable|null $previous
     */
    public function __construct(private readonly array $allowed, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct(405, $message, ['Allow' => implode(', ', $allowed)], [], $previous);
    }

    /**
     * Returns the methods that answer the path.
     *
     * @return array<int, string>
     */
    public function allowed(): array
    {
        return $this->allowed;
    }
}
