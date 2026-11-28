<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Transport for tests: answers from stubs and records every request.
 *
 *   $fake = Http::fake([
 *       'https://auth.uber.com/oauth/v2/token' => new HttpResponse(200, [], '{"access_token":"t","expires_in":3600}'),
 *       'https://api.uber.com/v1/eats/*'       => fn (array $request) => new HttpResponse(204),
 *       '*'                                    => new HttpResponse(404),
 *   ]);
 *   $fake->recorded();   // list of ['method', 'url', 'headers', 'body']
 *
 * A stub can be an HttpResponse, a callable(array $request): HttpResponse,
 * or a list of those (consumed in order, the last one repeats).
 */
final class FakeTransport implements Transport
{
    /**
     * Requests sent, in order
     * @var array<int, array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    private array $recorded = [];

    /**
     * @param array<string, HttpResponse|callable|array<int, HttpResponse|callable>> $stubs URL pattern (with *) => stub
     */
    public function __construct(private array $stubs = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function send(string $method, string $url, array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        $request = ['method' => strtoupper($method), 'url' => $url, 'headers' => $headers, 'body' => $body];
        $this->recorded[] = $request;

        foreach ($this->stubs as $pattern => &$stub) {
            if (!fnmatch($pattern, $url)) {
                continue;
            }
            $current = $stub;
            if (is_array($stub)) {
                $current = count($stub) > 1 ? array_shift($stub) : $stub[0];
            }
            if ($current instanceof ConnectionException) {
                throw $current;
            }
            return $current instanceof HttpResponse ? $current : $current($request);
        }
        unset($stub);

        return new HttpResponse(200);
    }

    /**
     * Returns the recorded requests.
     *
     * @return array<int, array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
