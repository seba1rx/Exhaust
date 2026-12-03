<?php

declare(strict_types=1);

namespace tests\Exhaust\Testing;

use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\HmacSignature;
use Exhaust\Queue\Queue;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use Exhaust\Testing\InteractsWithHttp;
use Exhaust\Tenancy\BelongsToTenant;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RecordingJob;

final class UberWebhookController
{
    public function receive(array $payload): Response
    {
        Queue::push(new RecordingJob($payload['event_id']), 'webhooks');
        return Response::json(['status' => 'queued', 'event' => $payload['event_id']], 202);
    }

    public function invalid(): never
    {
        throw new HttpException(422, 'Bad', details: ['field' => 'items']);
    }
}

final class ScopedThing extends Model
{
    use BelongsToTenant;

    protected $table = 'things';
}

final class UnscopedThing extends Model
{
    protected $table = 'things';
}

final class InteractsWithHttpTest extends TestCase
{
    use InteractsWithHttp;

    protected function router(): Router
    {
        $routes = new Route();
        $routes->group(['prefix' => 'webhooks', 'type' => 'api'], function (Route $r): void {
            $r->post('/uber', [UberWebhookController::class, 'receive'])->middleware([new HmacSignature('s3cret', 'X-Uber-Signature')])->name('uber');
            $r->post('/invalid', [UberWebhookController::class, 'invalid'])->name('invalid');
        });
        $routes->post('/screen/save', [UberWebhookController::class, 'invalid'])->name('screen.save');
        return new Router($routes->all());
    }

    protected function tearDown(): void
    {
        Queue::use(null);
    }

    public function test_signed_webhook(): void
    {
        $fake = Queue::fake();
        [$headers, $body] = $this->signed('s3cret', ['event_id' => 'e1'], 'X-Uber-Signature');

        $this->http('POST', '/webhooks/uber', $headers, $body)
            ->assertStatus(202)
            ->assertSuccessful()
            ->assertJson(['status' => 'queued'])
            ->assertJsonPath('event', 'e1')
            ->assertHeader('Content-Type', 'application/json; charset=utf-8');

        $this->assertSame(1, $fake->size('webhooks'));
    }

    public function test_bad_signature_and_errors_become_statuses(): void
    {
        $this->http('POST', '/webhooks/uber', ['X-Uber-Signature' => 'x'], '{}')->assertStatus(401);
        $this->json('POST', '/webhooks/invalid')->assertStatus(422)->assertJsonPath('field', 'items');
        $this->json('GET', '/nope')->assertStatus(404);
    }

    public function test_errors_of_spa_routes_are_json_by_default(): void
    {
        $this->http('POST', '/screen/save', ['X-Requested-With' => 'fetch'])
            ->assertStatus(422)
            ->assertJson(['error' => 'Bad', 'code' => 422, 'field' => 'items']);
    }

    public function test_errors_can_be_negotiated_like_production(): void
    {
        $this->negotiateErrorFormat = true;

        $this->http('POST', '/screen/save', ['X-Requested-With' => 'fetch'])
            ->assertStatus(422)
            ->assertJsonPath('dialog.error.text', 'Bad');
    }

    public function test_assertions_fail_on_mismatch(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->json('POST', '/webhooks/invalid')->assertJson(['field' => 'other']);
    }

    public function test_tenant_scoped_assertion(): void
    {
        $connection = new MySqlConnection(fn () => throw new \RuntimeException('no db'), 'test');
        $resolver = new ConnectionResolver(['test' => $connection]);
        $resolver->setDefaultConnection('test');
        Model::setConnectionResolver($resolver);

        try {
            $this->assertTenantScoped(ScopedThing::class, 3);

            $failed = false;
            try {
                $this->assertTenantScoped(UnscopedThing::class);
            } catch (AssertionFailedError) {
                $failed = true;
            }
            $this->assertTrue($failed, 'an unscoped model must fail the assertion');
        } finally {
            Model::unsetConnectionResolver();
        }
    }
    public function test_header_reads_a_header_by_any_case(): void
    {
        $r = new \Exhaust\Testing\TestResponse(Response::html('<p>x</p>'));

        $this->assertSame('text/html; charset=utf-8', $r->header('content-type'));
        $this->assertNull($r->header('X-Missing'));
    }

    public function test_assert_header_contains(): void
    {
        $r = new \Exhaust\Testing\TestResponse(Response::html('<p>x</p>'));
        $r->assertHeaderContains('Content-Type', 'text/html')->assertHeaderContains('content-type', 'charset=utf-8');

        try {
            $r->assertHeaderContains('Content-Type', 'application/json');
            $this->fail('a value that is not contained must fail');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Content-Type', $e->getMessage());
        }

        $this->expectException(AssertionFailedError::class);
        $r->assertHeaderContains('X-Missing', 'x');
    }
}
