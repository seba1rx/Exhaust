<?php

declare(strict_types=1);

namespace tests\Exhaust\Exceptions;

use Exhaust\Exceptions\BadRequestHttpException;
use Exhaust\Exceptions\ConflictHttpException;
use Exhaust\Exceptions\ForbiddenHttpException;
use Exhaust\Exceptions\HttpException;
use Exhaust\Exceptions\MethodNotAllowedHttpException;
use Exhaust\Exceptions\NotFoundHttpException;
use Exhaust\Exceptions\ServiceUnavailableHttpException;
use Exhaust\Exceptions\TooManyRequestsHttpException;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Exceptions\UnprocessableEntityHttpException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpExceptionsTest extends TestCase
{
    /** @return array<string, array{HttpException, int, string, array<string, string>, array<string, mixed>}> */
    public static function exceptions(): array
    {
        $previous = new \RuntimeException('cause');
        return [
            '400' => [new BadRequestHttpException('Bad JSON', ['at' => 3]), 400, 'Bad JSON', [], ['at' => 3]],
            '401 with challenge' => [new UnauthorizedHttpException('Bearer'), 401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer'], []],
            '401 without challenge' => [new UnauthorizedHttpException(null, 'Invalid signature'), 401, 'Invalid signature', [], []],
            '403' => [new ForbiddenHttpException(), 403, 'Forbidden', [], []],
            '404' => [new NotFoundHttpException('No order 5', previous: $previous), 404, 'No order 5', [], []],
            '405' => [new MethodNotAllowedHttpException(['GET', 'POST']), 405, 'Method Not Allowed', ['Allow' => 'GET, POST'], []],
            '409' => [new ConflictHttpException('Already paid'), 409, 'Already paid', [], []],
            '422' => [new UnprocessableEntityHttpException(['email' => 'required']), 422, 'Unprocessable Entity', [], ['errors' => ['email' => 'required']]],
            '429' => [new TooManyRequestsHttpException(30, '', ['X-RateLimit-Limit' => '5']), 429, 'Too Many Requests', ['Retry-After' => '30', 'X-RateLimit-Limit' => '5'], []],
            '503' => [new ServiceUnavailableHttpException(120), 503, 'Service Unavailable', ['Retry-After' => '120'], []],
            '503 without retry' => [new ServiceUnavailableHttpException(), 503, 'Service Unavailable', [], []],
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $details
     */
    #[DataProvider('exceptions')]
    public function test_status_message_headers_and_details(HttpException $e, int $status, string $message, array $headers, array $details): void
    {
        $this->assertInstanceOf(HttpException::class, $e);
        $this->assertSame($status, $e->getStatus());
        $this->assertSame($message, $e->getMessage());
        $this->assertSame($headers, $e->getHeaders());
        $this->assertSame($details, $e->getDetails());
    }

    public function test_method_not_allowed_exposes_allowed_methods_and_previous(): void
    {
        $previous = new \LogicException('x');
        $e = new MethodNotAllowedHttpException(['PUT'], 'Use PUT', $previous);

        $this->assertSame(['PUT'], $e->allowed());
        $this->assertSame($previous, $e->getPrevious());
    }

    public function test_new_reason_phrases(): void
    {
        $this->assertSame('Not Acceptable', HttpException::reason(406));
        $this->assertSame('Request Timeout', HttpException::reason(408));
        $this->assertSame('Gone', HttpException::reason(410));
        $this->assertSame('Precondition Failed', HttpException::reason(412));
        $this->assertSame('Not Implemented', HttpException::reason(501));
    }
}
