<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Sends one HTTP request. Implemented by CurlTransport and FakeTransport.
 */
interface Transport
{
    /**
     * Sends a request.
     *
     * @param string $method
     * @param string $url absolute URL
     * @param array<string, string> $headers
     * @param string $body
     * @param float $timeout total seconds
     * @param float $connectTimeout seconds to connect
     * @return HttpResponse
     * @throws ConnectionException when no response is received
     */
    public function send(string $method, string $url, array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse;
}
