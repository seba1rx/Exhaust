<?php

declare(strict_types=1);

namespace tests\Exhaust\Exceptions;

use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\HttpError;
use Exhaust\Exceptions\HttpException;
use Exhaust\Exceptions\Renderers\CommandsErrorRenderer;
use Exhaust\Exceptions\Renderers\HtmlErrorRenderer;
use Exhaust\Exceptions\Renderers\JsonErrorRenderer;
use Exhaust\Exceptions\Renderers\TextErrorRenderer;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use Exhaust\Response\Commands;
use Exhaust\Support\Paths;
use PHPUnit\Framework\TestCase;

final class ErrorRenderersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/exhaust-curtains-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/resources/html_curtains', 0775, true);
        mkdir($this->root . '/resources/html_courtains', 0775, true);
        Paths::setBase($this->root);
    }

    protected function tearDown(): void
    {
        Paths::setBase(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private static function request(): Request
    {
        return Request::create('GET', '/x');
    }

    public function test_json_body_is_the_1_1_body(): void
    {
        $error = HttpError::fromThrowable(new HttpException(422, 'Bad order', ['X-A' => '1'], ['field' => 'items']), 'rid', new ErrorOptions(), ResponseFormat::Json);
        $response = (new JsonErrorRenderer())->render($error, self::request());

        $this->assertSame('{"error":"Bad order","code":422,"request_id":"rid","field":"items"}', $response->getBody());
        $this->assertSame(422, $response->getStatus());
        $this->assertSame('1', $response->getHeader('X-A'));
    }

    public function test_json_replaces_invalid_utf8(): void
    {
        $response = (new JsonErrorRenderer())->render(HttpError::forStatus(409, 'r', "caf\xe9"), self::request());

        $this->assertSame("caf\u{FFFD}", $response->getJson()['error']);
    }

    public function test_json_debug_goes_under_exception(): void
    {
        $e = new \RuntimeException('boom');
        $error = HttpError::fromThrowable($e, 'rid', new ErrorOptions(debug: true), ResponseFormat::Json);

        $this->assertSame(
            ['error' => 'boom', 'code' => 500, 'request_id' => 'rid', 'exception' => ['class' => \RuntimeException::class, 'file' => __FILE__, 'line' => $e->getLine()]],
            (new JsonErrorRenderer())->render($error, self::request())->getJson()
        );
    }

    public function test_text_body(): void
    {
        $response = (new TextErrorRenderer())->render(HttpError::forStatus(405, 'r', headers: ['Allow' => 'GET']), self::request());

        $this->assertSame('405 Method Not Allowed', $response->getBody());
        $this->assertSame('text/plain; charset=utf-8', $response->getHeader('Content-Type'));
        $this->assertSame('GET', $response->getHeader('Allow'));
    }

    public function test_commands_body_is_valid_for_engeen_and_carries_json_fields(): void
    {
        $response = (new CommandsErrorRenderer())->render(HttpError::forStatus(404, 'rid'), self::request());
        $body = $response->getJson();

        $this->assertSame(404, $response->getStatus());
        $this->assertSame(['error' => ['text' => '404 Not Found']], $body['log']);
        $this->assertSame(['error' => ['title' => 'Not Found', 'text' => 'Not Found']], $body['dialog']);
        $this->assertSame(['Not Found', 404, 'rid'], [$body['error'], $body['code'], $body['request_id']]);

        unset($body['error'], $body['code'], $body['request_id']);
        $this->assertSame($body, Commands::validateCommands($body));
    }

    public function test_commands_hidden_server_error_uses_generic_text_and_debug_log(): void
    {
        $hidden = HttpError::fromThrowable(new \RuntimeException('secret'), 'r', new ErrorOptions(), ResponseFormat::Commands);
        $body = (new CommandsErrorRenderer())->render($hidden, self::request())->getJson();
        $this->assertSame(ErrorOptions::GENERIC_DIALOG_TEXT, $body['dialog']['error']['text']);
        $this->assertArrayNotHasKey('debug', $body['log']);

        $options = new ErrorOptions(debug: true);
        $shown = HttpError::fromThrowable(new \RuntimeException('secret'), 'r', $options, ResponseFormat::Commands);
        $body = (new CommandsErrorRenderer($options))->render($shown, self::request())->getJson();
        $this->assertSame('secret', $body['dialog']['error']['text']);
        $this->assertSame(\RuntimeException::class, $body['log']['debug']['text']);
        $this->assertSame('secret', $body['log']['debug']['details']['message']);
    }

    public function test_commands_dialog_texts_come_from_options(): void
    {
        $options = new ErrorOptions(dialogTitle: 'Error {status}', dialogText: '{reason}: {message}');
        $error = HttpError::forStatus(409, 'r', 'Already paid');
        $body = (new CommandsErrorRenderer($options))->render($error, self::request())->getJson();

        $this->assertSame(['title' => 'Error 409', 'text' => 'Conflict: Already paid'], $body['dialog']['error']);
    }

    public function test_html_curtain_lookup_order_and_variables(): void
    {
        $renderer = new HtmlErrorRenderer();
        $render = fn (int $status): string => $renderer->render(HttpError::forStatus($status, 'rid', 'msg'), self::request())->getBody();
        $curtains = $this->root . '/resources/html_curtains/';
        $old = $this->root . '/resources/html_courtains/';

        $this->assertSame('<h1>503 Service Unavailable</h1>', $render(503));

        file_put_contents($old . '500.html', 'old500');
        $this->assertSame('old500', $render(503));

        file_put_contents($curtains . '500.html', 'new500');
        $this->assertSame('new500', $render(503));

        file_put_contents($curtains . '5xx.html', '5xx');
        $this->assertSame('5xx', $render(503));

        file_put_contents($curtains . '503.html', '<?= $status ?>|<?= $message ?>|<?= $requestId ?>');
        $this->assertSame('503|msg|rid', $render(503));

        $this->assertSame('new500', $render(404), '500.html answers any status, as in 1.1');
        file_put_contents($old . '404.html', 'old404');
        $this->assertSame('new500', $render(404), 'html_curtains/ wins over html_courtains/');
        file_put_contents($curtains . '4xx.html', '4xx');
        $this->assertSame('4xx', $render(404));
        unlink($curtains . '4xx.html');
        unlink($curtains . '500.html');
        unlink($curtains . '5xx.html');
        unlink($curtains . '503.html');
        unlink($old . '500.html');
        $this->assertSame('old404', $render(404));
    }

    public function test_curtain_sees_the_1_1_variables(): void
    {
        file_put_contents($this->root . '/resources/html_curtains/500.html', '<?= get_class($t) ?>|<?= $t->getMessage() ?>|<?= var_export($conf, true) ?>|<?= $request->uri->path ?>|<?= var_export($debug, true) ?>');
        $renderer = new HtmlErrorRenderer(new ErrorOptions(debug: true));

        $thrown = HttpError::fromThrowable(new \RuntimeException('boom'), 'r', new ErrorOptions(debug: true), ResponseFormat::Html);
        $this->assertSame('RuntimeException|boom|NULL|/x|true', $renderer->render($thrown, self::request())->getBody());

        $bare = $renderer->render(HttpError::forStatus(404, 'r'), self::request())->getBody();
        $this->assertSame(HttpException::class . '|Not Found|NULL|/x|true', $bare);
    }

    public function test_html_response_has_status_and_headers(): void
    {
        $response = (new HtmlErrorRenderer())->render(HttpError::forStatus(503, 'r', headers: ['Retry-After' => '5']), self::request());

        $this->assertSame(503, $response->getStatus());
        $this->assertSame('5', $response->getHeader('Retry-After'));
        $this->assertSame('text/html; charset=utf-8', $response->getHeader('Content-Type'));
    }
}
