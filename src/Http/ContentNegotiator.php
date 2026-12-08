<?php

declare(strict_types=1);

namespace Exhaust\Http;

use Exhaust\Request\Request;

/**
 * Decides the body format of framework answers (errors, 404/405, maintenance).
 *
 * The single place that applies these rules, in order:
 *  1. raw route and the client does not want JSON   → Text
 *  2. api route, raw route wanting JSON, or headless → Json
 *  3. async request (X-Requested-With: xmlhttprequest or fetch) → Commands
 *  4. the client wants JSON (Accept / Content-Type)  → Json
 *  5. Accept mentions text/html (browsers)           → Html
 *  6. anything else (curl, wildcard or image Accept) → Text
 */
final class ContentNegotiator
{
    /**
     * Picks the format for a request.
     *
     * @param Request $request with its matched route, if any
     * @param bool $headless the app runs without template engine (config "headless")
     * @return ResponseFormat
     */
    public static function for(Request $request, bool $headless = false): ResponseFormat
    {
        $type = $request->routeType();
        $wantsJson = $request->wantsJson();

        return match (true) {
            $type === 'raw' && !$wantsJson => ResponseFormat::Text,
            $type === 'api' || $type === 'raw' || $headless || $request->isApiPath() => ResponseFormat::Json,
            $request->isAsync() => ResponseFormat::Commands,
            $wantsJson => ResponseFormat::Json,
            str_contains(strtolower((string) $request->header('accept', '')), 'text/html') => ResponseFormat::Html,
            default => ResponseFormat::Text,
        };
    }
}
