<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Thrown when no response arrived (DNS, refused, TLS, timeout).
 */
class ConnectionException extends \RuntimeException
{
    /**
     * False only when the transport knows that nothing reached the server
     * @var bool
     */
    private bool $mayHaveBeenSent = true;

    /**
     * Records that the failure happened before any byte of the request was sent.
     *
     * @return static this exception, for `throw (new ConnectionException($msg))->withNothingSent()`
     */
    public function withNothingSent(): static
    {
        $this->mayHaveBeenSent = false;
        return $this;
    }

    /**
     * Tells whether the server may have received (and processed) the request. When false, even a
     * non-idempotent request can be sent again.
     *
     * @return bool true when unsure
     */
    public function requestMayHaveBeenSent(): bool
    {
        return $this->mayHaveBeenSent;
    }
}
