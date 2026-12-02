<?php

declare(strict_types=1);

namespace tests\Exhaust\Request;

use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;
use Exhaust\Request\RequestType;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function test_create_builds_request_without_superglobals(): void
    {
        $request = Request::create('post', '/webhooks/uber?x=1', ['X-Signature' => 'abc'], '{"id":7}');

        $this->assertSame('POST', $request->getRequestMethod());
        $this->assertSame('/webhooks/uber', $request->uri->path);
        $this->assertSame('1', $request->getUriParam('x'));
        $this->assertSame('{"id":7}', $request->rawBody());
        $this->assertSame(7, $request->payload->id);
    }

    public function test_raw_body_is_kept_byte_for_byte(): void
    {
        $body = "{\"b\": 2,   \"a\": \"0012\"}\n";
        $request = Request::create('POST', '/x', [], $body);

        $this->assertSame($body, $request->rawBody());
        $this->assertSame('0012', $request->payload->a, 'leading-zero ids must stay strings');
    }

    public function test_headers_are_case_insensitive(): void
    {
        $request = Request::create('GET', '/', ['X-Uber-Signature' => 's1', 'Content-Type' => 'application/json']);

        $this->assertSame('s1', $request->header('x-uber-signature'));
        $this->assertSame('s1', $request->header('X-UBER-SIGNATURE'));
        $this->assertSame('application/json', $request->header('Content-Type'));
        $this->assertTrue($request->hasHeader('content-type'));
        $this->assertNull($request->header('missing'));
        $this->assertSame('d', $request->header('missing', 'd'));
        $this->assertArrayHasKey('x-uber-signature', $request->headers());
    }

    public function test_json_decodes_body(): void
    {
        $request = Request::create('POST', '/x', [], ['order' => ['id' => 'A1', 'items' => [['sku' => '001']]]]);

        $this->assertSame('A1', $request->json()['order']['id']);
        $this->assertSame('001', $request->json()['order']['items'][0]['sku']);
        $this->assertSame('application/json', $request->header('content-type'));
    }

    public function test_json_on_empty_body_returns_empty_array(): void
    {
        $this->assertSame([], Request::create('POST', '/x')->json());
    }

    public function test_json_throws_400_on_invalid_body(): void
    {
        $request = Request::create('POST', '/x', [], '{invalid');

        try {
            $request->json();
            $this->fail('Expected HttpException');
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatus());
        }
    }

    public function test_json_throws_400_on_scalar_body(): void
    {
        $this->expectException(HttpException::class);
        Request::create('POST', '/x', [], '"just a string"')->json();
    }

    public function test_bearer_token(): void
    {
        $this->assertSame('tok123', Request::create('GET', '/', ['Authorization' => 'Bearer tok123'])->bearerToken());
        $this->assertNull(Request::create('GET', '/', ['Authorization' => 'Basic abc'])->bearerToken());
        $this->assertNull(Request::create('GET', '/')->bearerToken());
    }

    public function test_redirect_authorization_header_is_detected(): void
    {
        $request = Request::create('GET', '/', [], '', ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer zz']);
        $this->assertSame('zz', $request->bearerToken());
    }

    public function test_request_type_from_header(): void
    {
        $this->assertSame(RequestType::Navigation, Request::create('POST', '/')->requestType);
        $this->assertSame(RequestType::XHR, Request::create('GET', '/', ['X-Requested-With' => 'XMLHttpRequest'])->requestType);
        $this->assertSame(RequestType::Fetch, Request::create('GET', '/', ['X-Requested-With' => 'fetch'])->requestType);
    }

    public function test_wants_json(): void
    {
        $this->assertTrue(Request::create('GET', '/', ['Accept' => 'application/json'])->wantsJson());
        $this->assertTrue(Request::create('POST', '/', [], ['a' => 1])->wantsJson());
        $this->assertFalse(Request::create('GET', '/', ['Accept' => 'text/html'])->wantsJson());
    }

    public function test_request_id_is_taken_from_header_or_generated(): void
    {
        $this->assertSame('abc-123', Request::create('GET', '/', ['X-Request-Id' => 'abc-123'])->id());

        $generated = Request::create('GET', '/', ['X-Request-Id' => "bad id\n"])->id();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $generated);
    }

    public function test_remote_address(): void
    {
        $this->assertSame('10.1.2.3', Request::create('GET', '/', [], '', ['REMOTE_ADDR' => '10.1.2.3'])->getRemoteAddress());
    }

    public function test_cast_rules(): void
    {
        $request = Request::create('POST', '/x', [], [
            'int' => '42', 'neg' => '-3', 'float' => '1.5', 'zero' => '0',
            'lead' => '007', 'big' => '12345678901234567890', 'sci' => '1e3',
            't' => 'true', 'f' => 'FALSE', 'null' => null, 'bool' => true, 'str' => 'abc',
        ]);
        $p = $request->payload;

        $this->assertSame(42, $p->int);
        $this->assertSame(-3, $p->neg);
        $this->assertSame(1.5, $p->float);
        $this->assertSame(0, $p->zero);
        $this->assertSame('007', $p->lead);
        $this->assertSame('12345678901234567890', $p->big, 'too big for int: kept as string');
        $this->assertSame('1e3', $p->sci);
        $this->assertTrue($p->t);
        $this->assertFalse($p->f, '"FALSE" must cast to false');
        $this->assertNull($p->null);
        $this->assertTrue($p->bool);
        $this->assertSame('abc', $p->str);
    }

    public function test_route_helpers_default_to_spa(): void
    {
        $request = Request::create('GET', '/');
        $this->assertSame('spa', $request->routeType());
        $this->assertFalse($request->isApiRoute());

        $request->route = ['type' => 'api'];
        $request->routeParams = ['id' => '5'];
        $this->assertTrue($request->isApiRoute());
        $this->assertSame('5', $request->routeParam('id'));
        $this->assertSame('x', $request->routeParam('nope', 'x'));
    }

    public function test_uri_params_initialized_without_query(): void
    {
        $this->assertNull(Request::create('GET', '/a')->getUriParam('missing'));
    }

    // --- 1.3: list payloads, uncast input ---

    public function test_top_level_json_list_is_not_merged_into_the_payload(): void
    {
        $request = Request::create("POST", "/x", [], "[1,2]");
        $this->assertSame([], $request->payloadAsArray());
        $this->assertSame([1, 2], $request->json());
        $this->assertEquals(new \stdClass(), $request->toObject($request->payload));
        $this->assertEquals((object) [1, 2], $request->toObject([1, 2]));
    }

    public function test_input_and_raw_string_keep_the_sent_value(): void
    {
        $request = Request::create("POST", "/x", [], ["password" => "123456", "price" => "1.50", "flag" => "TRUE", "n" => 5]);
        $this->assertSame(123456, $request->payload->password);
        $this->assertSame("123456", $request->rawString("password"));
        $this->assertSame("1.50", $request->rawString("price"));
        $this->assertSame("TRUE", $request->input("flag"));
        $this->assertSame(5, $request->input("n"));
        $this->assertNull($request->rawString("n"));
        $this->assertSame("d", $request->input("missing", "d"));

        $form = Request::create("POST", "/x?code=007");
        $this->assertSame("007", $form->rawString("code"));
    }
}
