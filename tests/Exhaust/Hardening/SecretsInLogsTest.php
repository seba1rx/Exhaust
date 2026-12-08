<?php

declare(strict_types=1);

namespace tests\Exhaust\Hardening;

use Exhaust\Exceptions\ForbiddenHttpException;
use Exhaust\Exceptions\HttpError;
use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\HttpException;
use Exhaust\Exceptions\Trace;
use Exhaust\Http\ResponseFormat;
use Exhaust\Logging\JsonLogger;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Security\Redactor;
use PHPUnit\Framework\TestCase;

final class SecretsInLogsTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorResponder::reset();
    }

    /** An exception thrown with the secret as an argument of a frame */
    private function thrownWith(string $secret): \RuntimeException
    {
        try {
            (static function (string $token): never {
                throw new \RuntimeException('boom');
            })($secret);
        } catch (\RuntimeException $e) {
            return $e;
        }
    }

    public function test_traces_never_carry_the_arguments_of_the_frames(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_len', '15');
        $e = $this->thrownWith('s3cr3t-token');
        $this->assertStringContainsString('s3cr3t', $e->getTraceAsString(), 'PHP itself includes the argument');
        ini_set('zend.exception_ignore_args', (string) $previous);
        ini_set('zend.exception_string_param_max_len', (string) $length);

        $trace = Trace::of($e);
        $this->assertStringNotContainsString('s3cr3t', $trace);
        $this->assertStringContainsString(__FILE__, $trace);
        $this->assertStringContainsString('#0 ', $trace);

        $debug = HttpError::fromThrowable($e, 'rid', new ErrorOptions(debug: true, showTrace: true), ResponseFormat::Json)->debug;
        $this->assertStringNotContainsString('s3cr3t', implode("\n", $debug['trace']));
    }

    public function test_an_incoming_request_id_with_a_line_break_is_replaced(): void
    {
        $this->assertSame('abc-1', Request::create('GET', '/', ['X-Request-Id' => 'abc-1'])->id());
        $this->assertStringNotContainsString("\n", Request::create('GET', '/', ['X-Request-Id' => "abc-1\n"])->id());
        $this->assertNotSame("abc-1\n", Request::create('GET', '/', ['X-Request-Id' => "abc-1\n"])->id());
    }

    public function test_the_logger_hides_bound_values_of_a_database_error(): void
    {
        $pdo = new \PDOException("SQLSTATE[23000]: Duplicate entry 's3cr3t' for key 'users.email' (SQL: insert ... s3cr3t)");
        $file = tempnam(sys_get_temp_dir(), 'exhaust-log-');
        (new JsonLogger($file))->error('failed', ['exception' => new \RuntimeException('x s3cr3t', 0, $pdo)]);
        $line = (string) file_get_contents($file);
        unlink($file);

        $this->assertStringNotContainsString('s3cr3t', $line);
        $this->assertStringContainsString('users.email', $line);
    }

    public function test_xml_bodies_mask_sensitive_elements(): void
    {
        $xml = '<?xml version="1.0"?><soap:Envelope xmlns:soap="x"><soap:Body><getSeed><Token>abc123</Token>'
            . '<ns:TOKEN id="1"><![CDATA[def456]]></ns:TOKEN><Password>p w</Password><Rut>1-9</Rut></getSeed></soap:Body></soap:Envelope>';

        $out = Redactor::redactBody($xml);

        $this->assertStringNotContainsString('abc123', $out);
        $this->assertStringNotContainsString('def456', $out);
        $this->assertStringNotContainsString('p w', $out);
        $this->assertStringContainsString('<Token>[REDACTED]</Token>', $out);
        $this->assertStringContainsString('<ns:TOKEN id="1">[REDACTED]</ns:TOKEN>', $out);
        $this->assertStringContainsString('<Rut>1-9</Rut>', $out);
    }

    public function test_xml_attributes_and_escaped_xml_inside_a_sensitive_element_are_masked(): void
    {
        $this->assertStringNotContainsString('abc', Redactor::redactBody('<a token="abc" id="2"/>'));
        $this->assertStringContainsString('id="2"', Redactor::redactBody('<a token="abc" id="2"/>'));
        $this->assertStringNotContainsString('abc', Redactor::redactBody('<token><inner>abc</inner></token>'));
        $this->assertStringNotContainsString('abc', Redactor::redactBody("<password>\n  abc\n</password>"));
    }

    public function test_an_error_code_travels_with_the_error(): void
    {
        $e = (new ForbiddenHttpException('Not in your plan'))->withErrorCode('feature_not_in_plan');
        $this->assertSame('feature_not_in_plan', $e->getErrorCode());

        ErrorResponder::withoutDefaultReporter();
        $r = ErrorResponder::respondAs($e, Request::create('GET', '/'), ResponseFormat::Json);
        $this->assertSame(403, $r->getJson()['code']);
        $this->assertSame('feature_not_in_plan', $r->getJson()['error_code']);

        $plain = ErrorResponder::respondAs(new HttpException(404), Request::create('GET', '/'), ResponseFormat::Json);
        $this->assertArrayNotHasKey('error_code', $plain->getJson());

        $this->assertSame('x_y', Response::error(409, errorCode: 'x_y')->getJson()['error_code']);
    }
}
