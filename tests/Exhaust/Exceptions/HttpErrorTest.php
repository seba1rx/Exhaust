<?php

declare(strict_types=1);

namespace tests\Exhaust\Exceptions;

use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\HttpError;
use Exhaust\Exceptions\TooManyRequestsHttpException;
use Exhaust\Http\ResponseFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpErrorTest extends TestCase
{
    public function test_http_exception_keeps_status_message_headers_and_details(): void
    {
        $e = new TooManyRequestsHttpException(9, 'Slow down', ['X-RateLimit-Limit' => '1']);
        $error = HttpError::fromThrowable($e, 'rid', new ErrorOptions(debug: true), ResponseFormat::Json);

        $this->assertSame(429, $error->status);
        $this->assertSame('Slow down', $error->message);
        $this->assertSame(['Retry-After' => '9', 'X-RateLimit-Limit' => '1'], $error->headers);
        $this->assertNull($error->debug);
        $this->assertSame($e, $error->exception);
    }

    /** @return array<string, array{ErrorOptions, ResponseFormat, bool}> */
    public static function revealCases(): array
    {
        return [
            'json, show_detail' => [new ErrorOptions(showDetail: true), ResponseFormat::Json, false],
            'text, show_detail' => [new ErrorOptions(showDetail: true), ResponseFormat::Text, false],
            'commands, show_detail' => [new ErrorOptions(showDetail: true), ResponseFormat::Commands, true],
            'html, show_detail' => [new ErrorOptions(showDetail: true), ResponseFormat::Html, true],
            'json, debug' => [new ErrorOptions(debug: true), ResponseFormat::Json, true],
            'commands, nothing' => [new ErrorOptions(), ResponseFormat::Commands, false],
        ];
    }

    #[DataProvider('revealCases')]
    public function test_internal_messages_are_shown_only_where_allowed(ErrorOptions $options, ResponseFormat $format, bool $shown): void
    {
        $error = HttpError::fromThrowable(new \RuntimeException('SQLSTATE secret'), 'rid', $options, $format);

        $this->assertSame(500, $error->status);
        $this->assertSame($shown ? 'SQLSTATE secret' : 'Internal Server Error', $error->message);
    }

    public function test_debug_data_follows_debug_and_trace_flags(): void
    {
        $e = new \RuntimeException('x');

        $this->assertNull(HttpError::fromThrowable($e, 'r', new ErrorOptions(showTrace: true), ResponseFormat::Json)->debug);

        $debug = HttpError::fromThrowable($e, 'r', new ErrorOptions(debug: true), ResponseFormat::Json)->debug;
        $this->assertSame(['class' => \RuntimeException::class, 'file' => __FILE__, 'line' => $e->getLine()], $debug);

        $withTrace = HttpError::fromThrowable($e, 'r', new ErrorOptions(debug: true, showTrace: true), ResponseFormat::Json)->debug;
        $this->assertIsArray($withTrace['trace']);
    }

    public function test_for_status(): void
    {
        $error = HttpError::forStatus(404, 'rid', headers: ['X-A' => '1']);

        $this->assertSame([404, 'Not Found', ['X-A' => '1'], 'rid'], [$error->status, $error->message, $error->headers, $error->requestId]);
        $this->assertNull($error->exception);
    }

    public function test_options_from_config_tolerate_missing_sections(): void
    {
        $this->assertEquals(new ErrorOptions(), ErrorOptions::fromConfig(null));
        $this->assertEquals(new ErrorOptions(), ErrorOptions::fromConfig(new \stdClass()));

        $conf = json_decode(json_encode([
            'debug' => ['backend' => true],
            'headless' => true,
            'exception' => ['show_detail' => true, 'show_trace' => true, 'dialog' => ['title' => 'Oops {status}', 'text' => 'Call us']],
        ]));
        $this->assertEquals(new ErrorOptions(true, true, true, true, 'Oops {status}', 'Call us'), ErrorOptions::fromConfig($conf));
    }
}
