<?php

declare(strict_types=1);

namespace tests\Exhaust\Http;

use Exhaust\Http\ContentNegotiator;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentNegotiatorTest extends TestCase
{
    /**
     * Expected format, written as the table of the design (route first, then client).
     */
    private static function expected(?string $type, ?string $xrw, string $accept, bool $headless): ResponseFormat
    {
        $json = str_contains($accept, 'json');
        if ($type === 'raw') {
            return $json ? ResponseFormat::Json : ResponseFormat::Text;
        }
        if ($type === 'api' || $headless) {
            return ResponseFormat::Json;
        }
        if ($xrw !== null) {
            return ResponseFormat::Commands;
        }
        if ($json) {
            return ResponseFormat::Json;
        }
        return $accept === 'text/html,application/xhtml+xml' ? ResponseFormat::Html : ResponseFormat::Text;
    }

    /** @return array<string, array{?string, ?string, string, bool}> */
    public static function matrix(): array
    {
        $cases = [];
        foreach ([null, 'spa', 'api', 'raw'] as $type) {
            foreach ([null, 'XMLHttpRequest', 'fetch'] as $xrw) {
                foreach (['application/json', 'text/html,application/xhtml+xml', '*/*', 'image/webp'] as $accept) {
                    foreach ([false, true] as $headless) {
                        $cases[sprintf('%s|%s|%s|%s', $type ?? 'none', $xrw ?? '-', $accept, $headless ? 'headless' : 'app')] = [$type, $xrw, $accept, $headless];
                    }
                }
            }
        }
        return $cases;
    }

    #[DataProvider('matrix')]
    public function test_matrix(?string $type, ?string $xrw, string $accept, bool $headless): void
    {
        $headers = ['Accept' => $accept] + ($xrw === null ? [] : ['X-Requested-With' => $xrw]);
        $request = Request::create('GET', '/x', $headers);
        $request->route = $type === null ? null : ['type' => $type, 'path' => '/x'];

        $this->assertSame(self::expected($type, $xrw, $accept, $headless), ContentNegotiator::for($request, $headless));
    }

    public function test_no_accept_header_is_text_and_json_body_is_json(): void
    {
        $this->assertSame(ResponseFormat::Text, ContentNegotiator::for(Request::create('POST', '/x')));
        $this->assertSame(ResponseFormat::Json, ContentNegotiator::for(Request::create('POST', '/x', [], ['a' => 1])));
    }
}
