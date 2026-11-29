<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\NotFoundController;
use tests\Exhaust\Fixtures\NotFoundResponseController;
use tests\Exhaust\Fixtures\RouteFixtures;

final class RouterNotFoundTest extends TestCase
{
    private static function router(?string $notFound = null): Router
    {
        return (new Router(['GET' => ['a' => RouteFixtures::route('/a')]]))->setNotFoundController($notFound);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function formats(): array
    {
        return [
            'json' => [['Accept' => 'application/json'], 'application/json; charset=utf-8'],
            'text' => [[], 'text/plain; charset=utf-8'],
            'commands' => [['X-Requested-With' => 'fetch'], 'application/json; charset=utf-8'],
            'html' => [['Accept' => 'text/html'], 'text/html; charset=utf-8'],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('formats')]
    public function test_405_with_allow_in_every_format(array $headers, string $contentType): void
    {
        $response = self::router()->dispatch(Request::create('DELETE', '/a', $headers));

        $this->assertSame(405, $response->getStatus());
        $this->assertSame('GET', $response->getHeader('Allow'));
        $this->assertSame($contentType, $response->getHeader('Content-Type'));
    }

    public function test_async_404_uses_the_app_not_found_commands_with_status_404(): void
    {
        $response = self::router(NotFoundController::class)->dispatch(Request::create('GET', '/missing', ['X-Requested-With' => 'XMLHttpRequest']));

        $this->assertSame(404, $response->getStatus());
        $this->assertSame(['html' => ['main' => '<p>Page not found</p>']], $response->getJson());
    }

    public function test_not_found_controller_response_is_kept_as_is(): void
    {
        $response = self::router(NotFoundResponseController::class)->dispatch(Request::create('GET', '/missing', ['X-Requested-With' => 'fetch']));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatus());
    }

    public function test_without_not_found_controller_async_gets_404_dialog(): void
    {
        $response = self::router()->dispatch(Request::create('GET', '/missing', ['X-Requested-With' => 'fetch']));

        $this->assertSame(404, $response->getStatus());
        $this->assertSame('Not Found', $response->getJson()['dialog']['error']['title']);
    }

    public function test_default_controller_class_that_does_not_exist_falls_back_to_dialog(): void
    {
        $router = new Router(['GET' => []]);
        $response = $router->dispatch(Request::create('GET', '/missing', ['X-Requested-With' => 'fetch']));

        $this->assertSame(404, $response->getStatus());
        $this->assertArrayHasKey('dialog', $response->getJson());
    }

    public function test_not_found_controller_is_not_used_for_json_clients(): void
    {
        $response = self::router(NotFoundController::class)->dispatch(Request::create('GET', '/missing', ['Accept' => 'application/json']));

        $this->assertSame(['error' => 'Not Found', 'code' => 404], array_intersect_key($response->getJson(), ['error' => 1, 'code' => 1]));
    }
}
