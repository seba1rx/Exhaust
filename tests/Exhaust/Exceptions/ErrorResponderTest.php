<?php

declare(strict_types=1);

namespace tests\Exhaust\Exceptions;

use Exhaust\Contracts\ErrorRendererBlueprint;
use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\HttpError;
use Exhaust\Exceptions\NotFoundHttpException;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use PHPUnit\Framework\TestCase;

final class TeapotRenderer implements ErrorRendererBlueprint
{
    public function render(HttpError $error, Request $request): Response
    {
        return Response::text('teapot ' . $error->status, $error->status);
    }
}

final class ErrorResponderTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorResponder::reset();
    }

    public function test_respond_negotiates_format_and_sets_request_id(): void
    {
        $e = new NotFoundHttpException();

        $json = ErrorResponder::respond($e, Request::create('GET', '/x', ['Accept' => 'application/json', 'X-Request-Id' => 'abc']));
        $this->assertSame(['error' => 'Not Found', 'code' => 404, 'request_id' => 'abc'], $json->getJson());
        $this->assertSame('abc', $json->getHeader('X-Request-Id'));

        $commands = ErrorResponder::respond($e, Request::create('GET', '/x', ['X-Requested-With' => 'fetch']));
        $this->assertArrayHasKey('dialog', $commands->getJson());

        $text = ErrorResponder::respond($e, Request::create('GET', '/x'));
        $this->assertSame('404 Not Found', $text->getBody());
        $this->assertNotNull($text->getHeader('X-Request-Id'));
    }

    public function test_use_replaces_and_restores_a_renderer(): void
    {
        $request = Request::create('GET', '/x');
        ErrorResponder::use(ResponseFormat::Text, new TeapotRenderer());
        $this->assertSame('teapot 404', ErrorResponder::forStatus(404, $request)->getBody());

        ErrorResponder::use(ResponseFormat::Text, null);
        $this->assertSame('404 Not Found', ErrorResponder::forStatus(404, $request)->getBody());
    }

    public function test_report_using_only_sees_server_errors(): void
    {
        $reported = [];
        ErrorResponder::reportUsing(function (\Throwable $e, Request $r) use (&$reported): void {
            $reported[] = $e->getMessage();
        });
        $request = Request::create('POST', '/x', ['Accept' => 'application/json']);

        ErrorResponder::respond(new NotFoundHttpException('client error'), $request);
        ErrorResponder::respond(new \RuntimeException('server error'), $request);

        $this->assertSame(['server error'], $reported);
    }

    public function test_failing_reporter_does_not_break_the_response(): void
    {
        $this->expectErrorLog();
        ErrorResponder::reportUsing(static fn () => throw new \LogicException('sentry down'));

        $response = ErrorResponder::respond(new \RuntimeException('x'), Request::create('GET', '/x', ['Accept' => 'application/json']));

        $this->assertSame(500, $response->getStatus());
    }

    public function test_reset_restores_defaults(): void
    {
        $this->expectErrorLog();
        $calls = 0;
        ErrorResponder::reportUsing(function () use (&$calls): void {
            $calls++;
        });
        ErrorResponder::use(ResponseFormat::Json, new TeapotRenderer());
        ErrorResponder::reset();

        $response = ErrorResponder::respond(new \RuntimeException('x'), Request::create('GET', '/x', ['Accept' => 'application/json']));
        $this->assertSame(0, $calls);
        $this->assertSame(500, $response->getJson()['code']);
    }

    public function test_options_hide_or_show_internal_messages(): void
    {
        $this->expectErrorLog();
        $request = Request::create('GET', '/x', ['Accept' => 'application/json']);

        $this->assertSame('Internal Server Error', ErrorResponder::respond(new \RuntimeException('secret'), $request, new ErrorOptions(showDetail: true))->getJson()['error']);
        $this->assertSame('secret', ErrorResponder::respond(new \RuntimeException('secret'), $request, new ErrorOptions(debug: true))->getJson()['error']);
    }

    public function test_without_request_answers_bare_500_in_three_formats(): void
    {
        $this->expectErrorLog();
        $e = new \RuntimeException('db down');

        $commands = ErrorResponder::withoutRequest($e, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'REQUEST_URI' => '/a']);
        $this->assertSame(500, $commands->getStatus());
        $this->assertSame(ErrorOptions::GENERIC_DIALOG_TEXT, $commands->getJson()['dialog']['error']['text']);

        $json = ErrorResponder::withoutRequest($e, ['HTTP_ACCEPT' => 'application/json']);
        $this->assertSame('Internal Server Error', $json->getJson()['error']);

        $html = ErrorResponder::withoutRequest($e, []);
        $this->assertSame('<h1>500 Internal Server Error</h1>', $html->getBody());
        $this->assertNotNull($html->getHeader('X-Request-Id'));
        $this->assertStringNotContainsString('db down', $commands->getBody() . $json->getBody() . $html->getBody());
    }
}
