<?php

declare(strict_types=1);

namespace tests\Exhaust\Response;

use Exhaust\App;
use Exhaust\Exceptions\ExceptionRenderer;
use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function test_json_response(): void
    {
        $response = Response::json(['ok' => true, 'name' => 'Ñandú/1'], 202);

        $this->assertSame(202, $response->getStatus());
        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type'));
        $this->assertSame('{"ok":true,"name":"Ñandú/1"}', $response->getBody());
    }

    public function test_fluent_setters(): void
    {
        $response = Response::text('hi')->status(201)->header('X-A', '1')->withHeaders(['X-B' => '2']);

        $this->assertSame(201, $response->getStatus());
        $this->assertSame(['Content-Type' => 'text/plain; charset=utf-8', 'X-A' => '1', 'X-B' => '2'], $response->getHeaders());
    }

    public function test_no_content_and_redirect(): void
    {
        $this->assertSame(204, Response::noContent()->getStatus());
        $redirect = Response::redirect('/login', 303);
        $this->assertSame(303, $redirect->getStatus());
        $this->assertSame('/login', $redirect->getHeader('Location'));
    }

    public function test_error_body(): void
    {
        $response = Response::error(422, 'Invalid', ['fields' => ['a' => 'required']], 'req-1');

        $this->assertSame(422, $response->getStatus());
        $this->assertSame(['error' => 'Invalid', 'code' => 422, 'request_id' => 'req-1', 'fields' => ['a' => 'required']], $response->getJson());
        $this->assertSame('Not Found', Response::error(404)->getJson()['error']);
    }

    public function test_send_writes_body_once(): void
    {
        $response = Response::text('body');
        ob_start();
        $response->send();
        $response->send();
        $this->assertSame('body', ob_get_clean());
        $this->assertTrue($response->isSent());
    }

    public function test_send_skips_body_for_204(): void
    {
        ob_start();
        (new Response('ignored', 204))->send();
        $this->assertSame('', ob_get_clean());
    }

    public function test_send_without_body_for_head(): void
    {
        $response = Response::text('body', 201);
        ob_start();
        $response->send(withBody: false);

        $this->assertSame('', ob_get_clean());
        $this->assertSame(201, http_response_code());
        $this->assertTrue($response->isSent());
    }

    /**
     * 419 (CSRF) goes out with an explicit status line, so Apache does not turn it into a 500.
     *
     * @return void
     */
    public function test_send_keeps_non_standard_status_with_known_reason(): void
    {
        ob_start();
        (new Response('expired', 419))->send();
        ob_end_clean();

        $this->assertSame(419, http_response_code());
    }

    /**
     * A status without a known reason phrase still goes out (http_response_code() fallback).
     *
     * @return void
     */
    public function test_send_keeps_status_without_known_reason(): void
    {
        ob_start();
        (new Response('multi', 207))->send();
        ob_end_clean();

        $this->assertSame(207, http_response_code());
    }

    public function test_app_to_response_normalizes_controller_results(): void
    {
        $this->assertSame(204, App::toResponse(null)->getStatus());
        $this->assertSame('pong', App::toResponse('pong')->getBody());
        $this->assertSame(['a' => 1], App::toResponse(['a' => 1])->getJson());
        $existing = Response::text('x');
        $this->assertSame($existing, App::toResponse($existing));
    }

    // --- ExceptionRenderer ---

    public function test_renderer_uses_http_exception_status_message_and_headers(): void
    {
        $request = Request::create('POST', '/hook', ['X-Request-Id' => 'r1']);
        $request->route = ['type' => 'api'];

        $response = ExceptionRenderer::render(new HttpException(429, 'Slow down', ['Retry-After' => '30'], ['limit' => 5]), $request);

        $this->assertSame(429, $response->getStatus());
        $this->assertSame(['error' => 'Slow down', 'code' => 429, 'request_id' => 'r1', 'limit' => 5], $response->getJson());
        $this->assertSame('30', $response->getHeader('Retry-After'));
        $this->assertSame('r1', $response->getHeader('X-Request-Id'));
    }

    public function test_renderer_hides_internal_errors_unless_debug(): void
    {
        $request = Request::create('POST', '/hook');
        $request->route = ['type' => 'api'];
        $error = new \RuntimeException('SQLSTATE secret details');

        $prev = ini_set('error_log', '/dev/null');
        $hidden = ExceptionRenderer::render($error, $request);
        $shown = ExceptionRenderer::render($error, $request, debug: true);
        ini_set('error_log', (string) $prev);

        $this->assertSame(500, $hidden->getStatus());
        $this->assertSame('Internal Server Error', $hidden->getJson()['error']);
        $this->assertArrayNotHasKey('exception', $hidden->getJson());
        $this->assertSame('SQLSTATE secret details', $shown->getJson()['error']);
        $this->assertSame(\RuntimeException::class, $shown->getJson()['exception']['class']);
    }

    public function test_renderer_raw_route_answers_text(): void
    {
        $request = Request::create('POST', '/raw');
        $request->route = ['type' => 'raw'];

        $response = ExceptionRenderer::render(new HttpException(401), $request);

        $this->assertSame('401 Unauthorized', $response->getBody());
        $this->assertStringStartsWith('text/plain', $response->getHeader('Content-Type'));
    }
}
