<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Thrown by HttpResponse::throw() on a 4xx/5xx answer.
 */
class RequestException extends \RuntimeException
{
    /**
     * @param HttpResponse $response the failed response
     */
    public function __construct(public readonly HttpResponse $response)
    {
        parent::__construct(sprintf('HTTP request failed with status %d: %s', $response->status(), mb_strimwidth($response->body(), 0, 300, '…')), $response->status());
    }
}
