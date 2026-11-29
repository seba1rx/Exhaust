<?php

declare(strict_types=1);

namespace tests\Exhaust\Exceptions;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

final class GlobalHandlerTest extends TestCase
{
    private const HANDLER = __DIR__ . '/../../../src/Exceptions/handler.php';

    public function test_fetch_request_gets_status_and_commands(): void
    {
        $handler = var_export(self::HANDLER, true);
        $result = Subprocess::run(<<<PHP
            require {$handler};
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            app()->conf = (object) ['debug' => (object) ['backend' => false]];
            app()->request = Exhaust\Request\Request::create('POST', '/save', ['X-Requested-With' => 'fetch']);
            ob_start();
            globalExceptionHandler(new Exhaust\Exceptions\HttpException(409, 'Already saved'));
            \$body = ob_get_clean();
            echo json_encode(['status' => http_response_code(), 'body' => json_decode(\$body, true)]);
            PHP);

        $this->assertSame(409, $result['status']);
        $this->assertSame(['text' => '409 Already saved'], $result['body']['log']['error']);
        $this->assertSame('Already saved', $result['body']['dialog']['error']['text']);
    }

    public function test_without_app_answers_bare_500(): void
    {
        $handler = var_export(self::HANDLER, true);
        $result = Subprocess::run(<<<PHP
            require {$handler};
            \$_SERVER['HTTP_ACCEPT'] = 'application/json';
            ob_start();
            globalExceptionHandler(new RuntimeException('config missing'));
            \$body = ob_get_clean();
            echo json_encode(['status' => http_response_code(), 'body' => json_decode(\$body, true)]);
            PHP);

        $this->assertSame(500, $result['status']);
        $this->assertSame('Internal Server Error', $result['body']['error']);
    }
}
