<?php

declare(strict_types=1);

namespace tests\Exhaust\Http;

use Exhaust\Http\Client\ConnectionException;
use Exhaust\Http\Client\CurlTransport;
use Exhaust\Http\Client\Http;
use Exhaust\Http\Client\HttpClient;
use Exhaust\Http\Client\HttpResponse;
use PHPUnit\Framework\TestCase;

/** Deciding a retry with the whole response, and knowing whether the request left */
final class RetryDecisionTest extends TestCase
{
    protected function tearDown(): void
    {
        Http::useTransport(null);
    }

    private function client(): HttpClient
    {
        return Http::client()->withSleeper(static function (int $ms): void {
        })->retry(3, 1);
    }

    public function test_a_predicate_decides_with_the_body(): void
    {
        $fake = Http::fake(['*' => [new HttpResponse(500, [], 'busy'), new HttpResponse(500, [], '<Fault>')]]);

        $response = $this->client()
            ->retryWhen(static fn (?HttpResponse $r): bool => $r !== null && !str_contains($r->body(), '<Fault>'))
            ->post('https://x.test/soap', 'x');

        $this->assertSame('<Fault>', $response->body());
        $this->assertCount(2, $fake->recorded());
    }

    public function test_a_predicate_sees_connection_errors_and_the_attempt(): void
    {
        $fake = Http::fake(['*' => [
            (new ConnectionException('refused'))->withNothingSent(),
            new ConnectionException('response lost'),
        ]]);
        $seen = [];

        try {
            $this->client()->retryWhen(static function (?HttpResponse $r, ?ConnectionException $e, int $attempt) use (&$seen): bool {
                $seen[] = $attempt;
                return $e !== null && !$e->requestMayHaveBeenSent();
            })->post('https://x.test/emit');
            $this->fail('The lost response must reach the caller');
        } catch (ConnectionException $e) {
            $this->assertSame('response lost', $e->getMessage());
        }

        $this->assertSame([1, 2], $seen);
        $this->assertCount(2, $fake->recorded());
    }

    public function test_the_number_of_retries_still_applies(): void
    {
        $fake = Http::fake(['*' => new HttpResponse(200)]);

        $this->client()->retryWhen(static fn (): bool => true)->get('https://x.test/');

        $this->assertCount(4, $fake->recorded());
    }

    public function test_curl_tells_a_refused_connection_from_a_lost_response(): void
    {
        $failure = static function (string $url): ConnectionException {
            try {
                (new CurlTransport())->send('POST', $url, [], 'x', 0.3, 0.3);
            } catch (ConnectionException $e) {
                return $e;
            }
            self::fail('The request did not fail');
        };

        $this->assertFalse($failure('http://127.0.0.1:1/')->requestMayHaveBeenSent());

        // accepts the connection and never answers
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertTrue($failure('http://' . stream_socket_get_name($server, false) . '/')->requestMayHaveBeenSent());
        fclose($server);
    }
}
