<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Response of an outgoing HTTP call.
 */
final class HttpResponse
{
    /**
     * Headers with lower-cased names
     * @var array<string, string>
     */
    private array $headers = [];

    /**
     * @param int $status HTTP status
     * @param array<string, string> $headers header name => value
     * @param string $body raw body
     */
    public function __construct(private readonly int $status, array $headers = [], private readonly string $body = '')
    {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower((string) $name)] = (string) $value;
        }
    }

    /**
     * Returns the status code.
     *
     * @return int
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * Returns the raw body.
     *
     * @return string
     */
    public function body(): string
    {
        return $this->body;
    }

    /**
     * Decodes a JSON body.
     *
     * @param string|null $key dot-notation key to extract, e.g. 'data.0.id'
     * @param mixed $default value when the key is missing or the body is not JSON
     * @return mixed
     */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        $data = json_decode($this->body, true);
        if ($key === null) {
            return $data ?? $default;
        }
        foreach (explode('.', $key) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return $default;
            }
            $data = $data[$segment];
        }
        return $data;
    }

    /**
     * Returns a header (case-insensitive).
     *
     * @param string $name
     * @return string|null
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Returns all headers (lower-cased names).
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Tells whether the status is 2xx.
     *
     * @return bool
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Tells whether the status is 4xx or 5xx.
     *
     * @return bool
     */
    public function failed(): bool
    {
        return $this->status >= 400;
    }

    /**
     * Throws when the status is 4xx/5xx.
     *
     * @return static
     * @throws RequestException
     */
    public function throw(): static
    {
        if ($this->failed()) {
            throw new RequestException($this);
        }
        return $this;
    }
}
