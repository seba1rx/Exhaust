<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

use Exhaust\Http\Client\OAuth\ClientCredentials;
use Exhaust\Security\Redactor;
use Psr\Log\LoggerInterface;

/**
 * Outgoing HTTP client with timeouts, retries and OAuth2.
 *
 *   $uber = Http::client()
 *       ->baseUrl('https://api.uber.com/v1/eats')
 *       ->withOAuth($uberTokens)              // ClientCredentials provider
 *       ->retry(3, 500)                       // 429/5xx/connection errors, honors Retry-After
 *       ->withLogger($logger);                // secrets redacted
 *
 *   $orders = $uber->get("/stores/{$storeId}/orders", ['limit' => 50])->throw()->json('orders');
 *
 * Each with*() call returns a modified copy, so a configured client can be shared.
 */
final class HttpClient
{
    /** Statuses retried by default */
    public const RETRY_STATUSES = [429, 500, 502, 503, 504];

    /** @var string URL prepended to relative paths */
    private string $baseUrl = '';

    /** @var array<string, string> headers sent with every request */
    private array $headers = ['Accept' => 'application/json'];

    /** @var float total seconds per attempt */
    private float $timeout = 10.0;

    /** @var float seconds to establish the connection */
    private float $connectTimeout = 5.0;

    /** @var int retries after the first attempt */
    private int $retries = 0;

    /** @var int base backoff in milliseconds */
    private int $retryDelayMs = 200;

    /** @var int cap of a single backoff wait in milliseconds */
    private int $maxRetryDelayMs = 30_000;

    /** @var array<int, int> statuses that trigger a retry */
    private array $retryStatuses = self::RETRY_STATUSES;

    /** Replaces the status list when set (see retryWhen()) */
    private ?\Closure $retryDecision = null;

    /** @var bool send array bodies form-encoded instead of JSON */
    private bool $asForm = false;

    /** @var ClientCredentials|null OAuth2 token provider */
    private ?ClientCredentials $oauth = null;

    /** @var LoggerInterface|null receives one entry per attempt */
    private ?LoggerInterface $logger = null;

    /**
     * Sleeps for the given milliseconds (replaceable in tests)
     * @var \Closure(int): void
     */
    private \Closure $sleeper;

    /**
     * @param Transport $transport
     */
    public function __construct(private readonly Transport $transport = new CurlTransport())
    {
        $this->sleeper = static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    /**
     * Sets a base URL prepended to relative paths.
     *
     * @param string $url
     * @return static
     */
    public function baseUrl(string $url): static
    {
        $clone = clone $this;
        $clone->baseUrl = rtrim($url, '/');
        return $clone;
    }

    /**
     * Adds headers.
     *
     * @param array<string, string> $headers
     * @return static
     */
    public function withHeaders(array $headers): static
    {
        $clone = clone $this;
        $clone->headers = array_merge($clone->headers, $headers);
        return $clone;
    }

    /**
     * Sets a static bearer token.
     *
     * @param string $token
     * @return static
     */
    public function withToken(string $token): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token]);
    }

    /**
     * Authenticates every request with an OAuth2 client-credentials token
     * (cached, refreshed before expiry, renewed once on a 401).
     *
     * @param ClientCredentials $provider
     * @return static
     */
    public function withOAuth(ClientCredentials $provider): static
    {
        $clone = clone $this;
        $clone->oauth = $provider;
        return $clone;
    }

    /**
     * Sets the timeouts.
     *
     * @param float $seconds total time per attempt
     * @param float|null $connectSeconds time to connect (unchanged when null)
     * @return static
     */
    public function timeout(float $seconds, ?float $connectSeconds = null): static
    {
        $clone = clone $this;
        $clone->timeout = $seconds;
        $clone->connectTimeout = $connectSeconds ?? min($clone->connectTimeout, $seconds);
        return $clone;
    }

    /**
     * Retries on 429/5xx and connection errors with exponential backoff
     * ($delayMs, 2x, 4x...), or the server's Retry-After when present.
     *
     * Note: retried POSTs may be processed twice by servers that are not
     * idempotent; send an Idempotency-Key header when the API supports it.
     *
     * @param int $times retries after the first attempt
     * @param int $delayMs base delay in milliseconds
     * @param array<int, int> $statuses statuses that trigger a retry
     * @param int $maxDelayMs cap of any single wait
     * @return static
     */
    public function retry(int $times, int $delayMs = 200, array $statuses = self::RETRY_STATUSES, int $maxDelayMs = 30_000): static
    {
        $clone = clone $this;
        $clone->retries = max(0, $times);
        $clone->retryDelayMs = max(0, $delayMs);
        $clone->retryStatuses = $statuses;
        $clone->maxRetryDelayMs = $maxDelayMs;
        return $clone;
    }

    /**
     * Decides each retry with the whole outcome instead of the status list, e.g. to give up on an
     * error the server answers with 500 every time, or to retry a POST only when nothing was sent:
     *
     *   ->retry(3)->retryWhen(fn (?HttpResponse $r, ?ConnectionException $e) => $e !== null && !$e->requestMayHaveBeenSent())
     *
     * retry() still sets how many retries there are and the delays.
     *
     * @param callable(?HttpResponse, ?ConnectionException, int): bool $decide receives the response or
     *                 the connection error, and the number of the attempt that just ended (from 1)
     * @return static
     */
    public function retryWhen(callable $decide): static
    {
        $clone = clone $this;
        $clone->retryDecision = \Closure::fromCallable($decide);
        return $clone;
    }

    /**
     * Sends array bodies as application/x-www-form-urlencoded instead of JSON.
     *
     * @return static
     */
    public function asForm(): static
    {
        $clone = clone $this;
        $clone->asForm = true;
        return $clone;
    }

    /**
     * Logs every attempt (method, url, status, ms) with secrets redacted.
     *
     * @param LoggerInterface $logger
     * @return static
     */
    public function withLogger(LoggerInterface $logger): static
    {
        $clone = clone $this;
        $clone->logger = $logger;
        return $clone;
    }

    /**
     * Replaces the sleep function (tests).
     *
     * @param \Closure(int): void $sleeper receives milliseconds
     * @return static
     */
    public function withSleeper(\Closure $sleeper): static
    {
        $clone = clone $this;
        $clone->sleeper = $sleeper;
        return $clone;
    }

    /**
     * GET request.
     *
     * @param string $url absolute or relative to baseUrl()
     * @param array<string, mixed> $query
     * @return HttpResponse
     */
    public function get(string $url, array $query = []): HttpResponse
    {
        return $this->send('GET', $this->withQuery($url, $query));
    }

    /**
     * POST request.
     *
     * @param string $url
     * @param array<mixed>|string $data array (JSON or form) or raw body
     * @return HttpResponse
     */
    public function post(string $url, array|string $data = []): HttpResponse
    {
        return $this->send('POST', $url, $data);
    }

    /**
     * PUT request.
     *
     * @param string $url
     * @param array<mixed>|string $data
     * @return HttpResponse
     */
    public function put(string $url, array|string $data = []): HttpResponse
    {
        return $this->send('PUT', $url, $data);
    }

    /**
     * PATCH request.
     *
     * @param string $url
     * @param array<mixed>|string $data
     * @return HttpResponse
     */
    public function patch(string $url, array|string $data = []): HttpResponse
    {
        return $this->send('PATCH', $url, $data);
    }

    /**
     * DELETE request.
     *
     * @param string $url
     * @param array<mixed>|string $data
     * @return HttpResponse
     */
    public function delete(string $url, array|string $data = []): HttpResponse
    {
        return $this->send('DELETE', $url, $data);
    }

    /**
     * Sends a request with the configured retries.
     *
     * @param string $method
     * @param string $url
     * @param array<mixed>|string|null $data
     * @return HttpResponse the last response (check status or call throw())
     * @throws ConnectionException when the last attempt got no response
     */
    public function send(string $method, string $url, array|string|null $data = null): HttpResponse
    {
        $fullUrl = $this->resolveUrl($url);
        $headers = $this->headers;
        $body = '';

        if (is_array($data) && ($data !== [] || !in_array($method, ['GET', 'HEAD', 'DELETE'], true))) {
            if ($this->asForm) {
                $body = http_build_query($data);
                $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            } else {
                $body = (string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $headers['Content-Type'] ??= 'application/json';
            }
        } elseif (is_string($data)) {
            $body = $data;
        }

        $attempt = 0;
        $renewedToken = false;
        while (true) {
            $attempt++;
            if ($this->oauth !== null) {
                $headers['Authorization'] = 'Bearer ' . $this->oauth->token();
            }

            $start = microtime(true);
            try {
                $response = $this->transport->send($method, $fullUrl, $headers, $body, $this->timeout, $this->connectTimeout);
            } catch (ConnectionException $e) {
                $this->log($method, $fullUrl, $headers, $body, null, $start, $attempt, $e->getMessage());
                if ($attempt > $this->retries || ($this->retryDecision !== null && !($this->retryDecision)(null, $e, $attempt))) {
                    throw $e;
                }
                ($this->sleeper)($this->backoffMs($attempt, null));
                continue;
            }
            $this->log($method, $fullUrl, $headers, $body, $response, $start, $attempt);

            if ($response->status() === 401 && $this->oauth !== null && !$renewedToken) {
                $this->oauth->invalidate();
                $renewedToken = true;
                $attempt--;
                continue;
            }

            if ($attempt > $this->retries) {
                return $response;
            }
            $again = $this->retryDecision !== null
                ? ($this->retryDecision)($response, null, $attempt)
                : in_array($response->status(), $this->retryStatuses, true);
            if (!$again) {
                return $response;
            }
            ($this->sleeper)($this->backoffMs($attempt, $response));
        }
    }

    /**
     * Computes the wait before the next attempt.
     *
     * @param int $attempt attempt that just failed (1-based)
     * @param HttpResponse|null $response to read Retry-After from
     * @return int milliseconds
     */
    private function backoffMs(int $attempt, ?HttpResponse $response): int
    {
        $retryAfter = $response?->header('retry-after');
        if ($retryAfter !== null && $retryAfter !== '') {
            if (ctype_digit($retryAfter)) {
                return min($this->maxRetryDelayMs, (int) $retryAfter * 1000);
            }
            $when = strtotime($retryAfter);
            if ($when !== false) {
                return min($this->maxRetryDelayMs, max(0, ($when - time()) * 1000));
            }
        }
        return min($this->maxRetryDelayMs, $this->retryDelayMs * (2 ** ($attempt - 1)));
    }

    /**
     * Joins the base URL and a path.
     *
     * @param string $url
     * @return string
     */
    private function resolveUrl(string $url): string
    {
        if (preg_match('#^https?://#i', $url) || $this->baseUrl === '') {
            return $url;
        }
        return $this->baseUrl . '/' . ltrim($url, '/');
    }

    /**
     * Appends query parameters.
     *
     * @param string $url
     * @param array<string, mixed> $query
     * @return string
     */
    private function withQuery(string $url, array $query): string
    {
        if ($query === []) {
            return $url;
        }
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }

    /**
     * Logs one attempt with headers and bodies redacted.
     *
     * @param string $method
     * @param string $url
     * @param array<string, string> $headers
     * @param string $body
     * @param HttpResponse|null $response null on connection error
     * @param float $start microtime of the attempt
     * @param int $attempt
     * @param string|null $error connection error message
     * @return void a line is written to the logger, if any
     */
    private function log(string $method, string $url, array $headers, string $body, ?HttpResponse $response, float $start, int $attempt, ?string $error = null): void
    {
        if ($this->logger === null) {
            return;
        }
        $context = [
            'method' => $method,
            'url' => preg_replace('/([?&](?:[^=&]*(?:token|secret|key|signature)[^=&]*)=)[^&]*/i', '$1[REDACTED]', $url),
            'attempt' => $attempt,
            'ms' => round((microtime(true) - $start) * 1000, 1),
            'request_headers' => Redactor::redact($headers),
            'request_body' => mb_strimwidth(Redactor::redactBody($body), 0, 2000, '…'),
        ];
        if ($response === null) {
            $this->logger->warning('HTTP request failed', $context + ['error' => $error]);
            return;
        }
        $context += [
            'status' => $response->status(),
            'response_body' => mb_strimwidth(Redactor::redactBody($response->body()), 0, 2000, '…'),
        ];
        $response->failed()
            ? $this->logger->warning('HTTP request', $context)
            : $this->logger->info('HTTP request', $context);
    }
}
