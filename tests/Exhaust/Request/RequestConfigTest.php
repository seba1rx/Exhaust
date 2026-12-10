<?php

declare(strict_types=1);

namespace tests\Exhaust\Request;

use Exhaust\Request\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * Request options read from app()->conf. Defining app() would change every
 * other test of the process, so the configured cases run in a subprocess.
 */
final class RequestConfigTest extends TestCase
{
    private const BODY = ['note' => null, 'items' => [['sku' => null, 'qty' => '2']], 'flag' => 'TRUE', 'off' => false];

    /**
     * Builds requests in a subprocess whose app config is $conf.
     *
     * @param array<string, mixed> $conf
     * @param string $code PHP code that sets $out
     * @return array<mixed>
     */
    private static function withApp(array $conf, string $code): array
    {
        $exported = var_export($conf, true);
        return Subprocess::run(<<<PHP
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            app()->conf = json_decode(json_encode({$exported}));
            \$log = new class extends Psr\Log\AbstractLogger {
                public array \$records = [];
                public function log(\$level, \Stringable|string \$message, array \$context = []): void { \$this->records[] = (string) \$message; }
            };
            Exhaust\Logging\Log::extend('app', \$log);
            \$out = [];
            {$code}
            echo json_encode(\$out);
            PHP);
    }

    public function test_null_stays_null_without_flag_or_app(): void
    {
        $payload = Request::create('POST', '/x', [], self::BODY)->payloadAsArray();

        $this->assertNull($payload['note']);
        $this->assertNull($payload['items'][0]['sku']);
        $this->assertSame(2, $payload['items'][0]['qty']);
    }

    public function test_flag_turns_null_into_empty_string_at_any_depth(): void
    {
        $body = var_export(self::BODY, true);
        $out = self::withApp(['request' => ['legacy_null_as_empty_string' => true], 'debug' => ['backend' => true]], <<<PHP
            \$request = Exhaust\Request\Request::create('POST', '/x', [], {$body});
            \$out['payload'] = \$request->payloadAsArray();
            \$request->setToPayload('later', null);
            \$out['later'] = \$request->payload->later;
            \$out['form'] = (new Exhaust\Request\Request(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'x'], '', ['n' => 'TRUE', 'z' => '007']))->payloadAsArray();
            \$out['warnings'] = \$log->records;
            PHP);

        $this->assertSame(['note' => '', 'items' => [['sku' => '', 'qty' => 2]], 'flag' => true, 'off' => false], $out['payload']);
        $this->assertSame('', $out['later']);
        $this->assertSame(['n' => true, 'z' => '007'], $out['form']);
        $this->assertCount(1, $out['warnings'], 'one deprecation notice per request');
        $this->assertStringContainsString('legacy_null_as_empty_string', $out['warnings'][0]);
    }

    public function test_no_deprecation_notice_without_debug(): void
    {
        $body = var_export(self::BODY, true);
        $out = self::withApp(['request' => ['legacy_null_as_empty_string' => true], 'debug' => ['backend' => false]], <<<PHP
            \$out['note'] = Exhaust\Request\Request::create('POST', '/x', [], {$body})->payload->note;
            \$out['warnings'] = \$log->records;
            PHP);

        $this->assertSame(['note' => '', 'warnings' => []], $out);
    }

    public function test_text_fields_keep_the_exact_string_at_any_depth(): void
    {
        $out = self::withApp(['request' => ['text_fields' => ['rut', 'codigo*', 'tags']]], <<<'PHP'
            $request = Exhaust\Request\Request::create('POST', '/x', [], [
                'rut' => '12345678',
                'qty' => '3',
                'items' => [['codigo' => '1.10', 'codigo_alt' => 'TRUE', 'sku_codigo' => '5', 'price' => '1.50']],
                'tags' => ['10', '2.50'],
            ]);
            $out['payload'] = $request->payloadAsArray();
            PHP);

        $this->assertSame([
            'rut' => '12345678',
            'qty' => 3,
            'items' => [['codigo' => '1.10', 'codigo_alt' => 'TRUE', 'sku_codigo' => 5, 'price' => 1.5]],
            'tags' => ['10', '2.50'],
        ], $out['payload']);
    }

    public function test_text_fields_apply_to_form_variables_and_set_to_payload(): void
    {
        $out = self::withApp(['request' => ['text_fields' => ['code']]], <<<'PHP'
            $request = new Exhaust\Request\Request(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'x'], '', ['code' => '42', 'lines' => [['code' => 'false', 'n' => '1']]]);
            $out['form'] = $request->payloadAsArray();
            $request->setToPayload('code', '9');
            $out['later'] = $request->payload->code;
            $request->setPayload(['code' => '8']);
            $out['again'] = $request->payload->code;
            PHP);

        $this->assertSame(['code' => '42', 'lines' => [['code' => 'false', 'n' => 1]]], $out['form']);
        $this->assertSame('9', $out['later']);
        $this->assertSame('8', $out['again']);
    }

    public function test_a_text_field_keeps_the_json_type_and_still_casts_the_objects_inside(): void
    {
        $out = self::withApp(['request' => ['text_fields' => ['detail'], 'legacy_null_as_empty_string' => true]], <<<'PHP'
            $out['payload'] = Exhaust\Request\Request::create('POST', '/x', [], [
                'detail' => ['qty' => '2', 'detail' => 7],
                'other' => ['detail' => null],
            ])->payloadAsArray();
            PHP);

        $this->assertSame(['detail' => ['qty' => 2, 'detail' => 7], 'other' => ['detail' => '']], $out['payload']);
    }

    public function test_a_lone_asterisk_turns_casting_off(): void
    {
        $out = self::withApp(['request' => ['text_fields' => ['*']]], <<<'PHP'
            $out['payload'] = Exhaust\Request\Request::create('POST', '/x', [], ['a' => '1', 'b' => [['c' => 'TRUE']], 'd' => ['2']])->payloadAsArray();
            PHP);

        $this->assertSame(['a' => '1', 'b' => [['c' => 'TRUE']], 'd' => ['2']], $out['payload']);
    }

    /** @return array<string, array{array<int, string>, string, bool}> */
    public static function ignoreCases(): array
    {
        return [
            '/assets exact' => [['assets'], '/assets', true],
            '/assets/ trailing' => [['assets'], '/assets/', true],
            '/assets/x.js' => [['assets'], '/assets/x.js', true],
            '/assetsx' => [['assets'], '/assetsx', false],
            'root' => [['assets'], '/', false],
            '/x/assets' => [['assets'], '/x/assets', false],
            "entry '/assets'" => [['/assets'], '/assets/vendor/a.js', true],
            "entry 'assets/'" => [['assets/'], '/assets/vendor/a.js', true],
            "entry 'assets/vendor'" => [['assets/vendor'], '/assets/vendor/a.js', true],
            "entry 'assets/vendor' other dir" => [['assets/vendor'], '/assets/x.js', false],
            'empty entry ignores nothing' => [['', '/'], '/anything', false],
        ];
    }

    /** @param array<int, string> $ignore */
    #[DataProvider('ignoreCases')]
    public function test_ignored_paths_match_whole_leading_segments(array $ignore, string $path, bool $ignored): void
    {
        $exportedPath = var_export($path, true);
        $out = self::withApp(['request' => ['ignore' => $ignore]], <<<PHP
            \$out['ignored'] = Exhaust\Request\Request::create('GET', {$exportedPath})->shouldBeIgnored;
            PHP);

        $this->assertSame($ignored, $out['ignored']);
    }
}
