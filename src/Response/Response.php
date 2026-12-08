<?php

declare(strict_types=1);

namespace Exhaust\Response;

use Exhaust\Exceptions\HttpException;

/**
 * An HTTP response a controller (or middleware) returns instead of Commands.
 *
 * The framework sends it and ends the request, so controllers never need
 * echo + exit. Mostly used by api/raw routes (webhooks, server-to-server
 * clients), but any route may return one.
 *
 *   return Response::json(['ok' => true], 202);
 *   return Response::noContent();
 *   return Response::text('pong')->header('Cache-Control', 'no-store');
 */
class Response
{
    /**
     * Headers to send, keyed by lower-cased name: [original name, value]
     * @var array<string, array{0: string, 1: string}>
     */
    private array $headers = [];

    /**
     * Whether send() already ran
     * @var bool
     */
    private bool $sent = false;

    /**
     * @param string $body raw body
     * @param int $status HTTP status code
     * @param array<string, string> $headers header name => value
     */
    public function __construct(private string $body = '', private int $status = 200, array $headers = [])
    {
        foreach ($headers as $name => $value) {
            $this->header($name, $value);
        }
    }

    /**
     * Builds a JSON response.
     *
     * @param mixed $data anything json_encode accepts
     * @param int $status HTTP status code
     * @param array<string, string> $headers extra headers
     * @param int $flags extra json_encode flags, e.g. JSON_INVALID_UTF8_SUBSTITUTE
     * @return static
     * @throws \JsonException when $data can not be encoded
     */
    public static function json(mixed $data, int $status = 200, array $headers = [], int $flags = 0): static
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | $flags);
        return new static($body, $status, ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    /**
     * Builds a plain text response.
     *
     * @param string $text
     * @param int $status HTTP status code
     * @param array<string, string> $headers extra headers
     * @return static
     */
    public static function text(string $text, int $status = 200, array $headers = []): static
    {
        return new static($text, $status, ['Content-Type' => 'text/plain; charset=utf-8'] + $headers);
    }

    /**
     * Builds an HTML response.
     *
     * @param string $html
     * @param int $status HTTP status code
     * @param array<string, string> $headers extra headers
     * @return static
     */
    public static function html(string $html, int $status = 200, array $headers = []): static
    {
        return new static($html, $status, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    /**
     * Builds an empty 204 response.
     *
     * @param array<string, string> $headers extra headers
     * @return static
     */
    public static function noContent(array $headers = []): static
    {
        return new static('', 204, $headers);
    }

    /**
     * Builds a redirect response.
     *
     * @param string $url target location
     * @param int $status 301, 302, 303, 307 or 308
     * @return static
     */
    public static function redirect(string $url, int $status = 302): static
    {
        return new static('', $status, ['Location' => $url]);
    }

    /**
     * Builds the standard JSON error body used by api routes: {error, code, request_id}.
     *
     * @param int $status HTTP status code
     * @param string|null $message defaults to the reason phrase of the status
     * @param array<string, mixed> $details extra fields merged into the body
     * @param string|null $requestId correlation id to echo back
     * @param int $flags extra json_encode flags, e.g. JSON_INVALID_UTF8_SUBSTITUTE
     * @return static
     * @throws \JsonException when the body can not be encoded
     */
    public static function error(int $status, ?string $message = null, array $details = [], ?string $requestId = null, int $flags = 0, ?string $errorCode = null): static
    {
        $body = ['error' => $message ?? HttpException::reason($status), 'code' => $status];
        if ($errorCode !== null) {
            $body['error_code'] = $errorCode;
        }
        if ($requestId !== null) {
            $body['request_id'] = $requestId;
        }
        return static::json($body + $details, $status, [], $flags);
    }

    /**
     * Changes the status code.
     *
     * @param int $status
     * @return static
     */
    public function status(int $status): static
    {
        $this->status = $status;
        return $this;
    }

    /**
     * Sets (or replaces) a header.
     *
     * @param string $name header name (case-insensitive)
     * @param string $value
     * @return static
     */
    public function header(string $name, string $value): static
    {
        $this->headers[strtolower($name)] = [$name, $value];
        return $this;
    }

    /**
     * Sets several headers at once.
     *
     * @param array<string, string> $headers
     * @return static
     */
    public function withHeaders(array $headers): static
    {
        foreach ($headers as $name => $value) {
            $this->header($name, $value);
        }
        return $this;
    }

    /**
     * Replaces the body.
     *
     * @param string $body
     * @return static
     */
    public function body(string $body): static
    {
        $this->body = $body;
        return $this;
    }

    /**
     * Returns the status code.
     *
     * @return int
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * Returns the body.
     *
     * @return string
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * Returns a header value (case-insensitive name).
     *
     * @param string $name
     * @return string|null null when not set
     */
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)][1] ?? null;
    }

    /**
     * Returns all headers as name => value, with their original names.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        $out = [];
        foreach ($this->headers as [$name, $value]) {
            $out[$name] = $value;
        }
        return $out;
    }

    /**
     * Decodes a JSON body (handy in tests).
     *
     * @return mixed the decoded body, null when it is not JSON
     */
    public function getJson(): mixed
    {
        return json_decode($this->body, true);
    }

    /**
     * Tells whether send() already ran.
     *
     * @return bool
     */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /**
     * Writes status, headers and body to the output.
     *
     * Headers are skipped when output already started; the body is written
     * unless $withBody is false. Calling it twice does nothing the second time.
     *
     * @param bool $withBody false for HEAD requests: status and headers only
     * @return void emits the response
     */
    public function send(bool $withBody = true): void
    {
        if ($this->sent) {
            return;
        }
        $this->sent = true;

        if (!headers_sent()) {
            $this->sendStatusLine();
            foreach ($this->headers as [$name, $value]) {
                header($name . ': ' . $value, true);
            }
        }

        if ($withBody && $this->status !== 204 && $this->status !== 304) {
            echo $this->body;
        }
    }

    /**
     * Sends the status with an explicit status line when its reason phrase is known.
     *
     * Apache + mod_php turns a code it does not know (419 of the CSRF check) into a
     * "500 Internal Server Error" when only http_response_code() is set; a full status
     * line ("HTTP/1.1 419 Page Expired") reaches the client unchanged. Codes without a
     * known phrase fall back to http_response_code().
     *
     * @return void the status is set for the current response
     */
    private function sendStatusLine(): void
    {
        $reason = HttpException::reason($this->status);
        if ($reason === 'Error') {
            http_response_code($this->status);
            return;
        }
        $protocol = (string) ($_SERVER['SERVER_PROTOCOL'] ?? '');
        if (preg_match('#^HTTP/\d(\.\d)?$#', $protocol) !== 1) {
            $protocol = 'HTTP/1.1';
        }
        header("{$protocol} {$this->status} {$reason}", true, $this->status);
    }
}
