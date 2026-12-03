<?php

declare(strict_types=1);

namespace Exhaust\Testing;

use Exhaust\Response\Response;
use PHPUnit\Framework\Assert;

/**
 * Response returned by InteractsWithHttp, with PHPUnit assertions.
 *
 *   $this->http('POST', '/webhooks/uber', $headers, $body)
 *        ->assertStatus(202)
 *        ->assertJsonPath('status', 'queued');
 */
final class TestResponse
{
    /**
     * @param Response $response the response produced by the app
     */
    public function __construct(public readonly Response $response)
    {
    }

    /**
     * Asserts the status code.
     *
     * @param int $status
     * @return static
     */
    public function assertStatus(int $status): static
    {
        Assert::assertSame($status, $this->response->getStatus(), 'Unexpected status. Body: ' . mb_strimwidth($this->response->getBody(), 0, 500, '…'));
        return $this;
    }

    /**
     * Asserts a 2xx status.
     *
     * @return static
     */
    public function assertSuccessful(): static
    {
        $status = $this->response->getStatus();
        Assert::assertTrue($status >= 200 && $status < 300, "Expected a 2xx status, got {$status}. Body: " . mb_strimwidth($this->response->getBody(), 0, 500, '…'));
        return $this;
    }

    /**
     * Asserts the JSON body contains the given subset (recursively).
     *
     * @param array<mixed> $subset
     * @return static
     */
    public function assertJson(array $subset): static
    {
        $json = $this->json();
        Assert::assertIsArray($json, 'The body is not JSON: ' . mb_strimwidth($this->response->getBody(), 0, 500, '…'));
        self::assertSubset($subset, $json, '');
        return $this;
    }

    /**
     * Asserts the value at a dot-notation path of the JSON body.
     *
     * @param string $path e.g. 'items.0.sku'
     * @param mixed $expected
     * @return static
     */
    public function assertJsonPath(string $path, mixed $expected): static
    {
        Assert::assertSame($expected, $this->json($path), "Unexpected value at '{$path}'");
        return $this;
    }

    /**
     * Asserts a header is present (and optionally its value).
     *
     * @param string $name
     * @param string|null $value
     * @return static
     */
    public function assertHeader(string $name, ?string $value = null): static
    {
        $actual = $this->response->getHeader($name);
        Assert::assertNotNull($actual, "Header '{$name}' is missing");
        if ($value !== null) {
            Assert::assertSame($value, $actual, "Unexpected value of header '{$name}'");
        }
        return $this;
    }

    /**
     * Asserts a header is present and its value contains the given text.
     *
     *   $response->assertHeaderContains('Content-Type', 'text/html');
     *
     * @param string $name header name (case-insensitive)
     * @param string $needle text the value must contain
     * @return static
     */
    public function assertHeaderContains(string $name, string $needle): static
    {
        $actual = $this->response->getHeader($name);
        Assert::assertNotNull($actual, "Header '{$name}' is missing");
        Assert::assertStringContainsString($needle, $actual, "Header '{$name}' does not contain '{$needle}'");
        return $this;
    }

    /**
     * Returns a header value.
     *
     * @param string $name header name (case-insensitive)
     * @return string|null null when the header is not set
     */
    public function header(string $name): ?string
    {
        return $this->response->getHeader($name);
    }

    /**
     * Decodes the JSON body, optionally at a dot-notation path.
     *
     * @param string|null $path
     * @return mixed null when missing
     */
    public function json(?string $path = null): mixed
    {
        $data = $this->response->getJson();
        if ($path === null) {
            return $data;
        }
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return null;
            }
            $data = $data[$segment];
        }
        return $data;
    }

    /**
     * Returns the raw body.
     *
     * @return string
     */
    public function body(): string
    {
        return $this->response->getBody();
    }

    /**
     * Recursively checks that $expected is contained in $actual.
     *
     * @param array<mixed> $expected
     * @param array<mixed> $actual
     * @param string $path for messages
     * @return void fails the test on a mismatch
     */
    private static function assertSubset(array $expected, array $actual, string $path): void
    {
        foreach ($expected as $key => $value) {
            $at = ltrim($path . '.' . $key, '.');
            Assert::assertArrayHasKey($key, $actual, "Missing JSON key '{$at}'");
            if (is_array($value) && is_array($actual[$key])) {
                self::assertSubset($value, $actual[$key], $at);
            } else {
                Assert::assertSame($value, $actual[$key], "Unexpected value at '{$at}'");
            }
        }
    }
}
