<?php

declare(strict_types=1);

namespace tests\Exhaust\Hardening;

use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use PHPUnit\Framework\TestCase;

/** What the SPA gets in its error dialog */
final class ErrorDialogTest extends TestCase
{
    protected function setUp(): void
    {
        ErrorResponder::withoutDefaultReporter();
    }

    protected function tearDown(): void
    {
        ErrorResponder::reset();
    }

    /**
     * @return array<mixed>
     */
    private static function commands(HttpException $e): array
    {
        return ErrorResponder::respondAs($e, Request::create('POST', '/x', ['X-Requested-With' => 'fetch']), ResponseFormat::Commands)->getJson();
    }

    public function test_the_commands_answer_carries_the_error_code(): void
    {
        $this->assertSame('plan', self::commands((new HttpException(403, 'No'))->withErrorCode('plan'))['error_code']);
        $this->assertArrayNotHasKey('error_code', self::commands(new HttpException(403, 'No')));
    }

    public function test_an_expired_page_offers_to_reload(): void
    {
        $dialog = self::commands(new HttpException(419, 'The page expired, reload it and try again'))['dialog']['error'];

        $this->assertSame(['text' => 'Reload', 'callback' => 'location.reload()'], $dialog['buttons']['confirm']);
        $this->assertArrayNotHasKey('buttons', self::commands(new HttpException(403))['dialog']['error']);
    }
}
