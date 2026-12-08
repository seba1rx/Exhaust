<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Transport based on the curl extension.
 */
final class CurlTransport implements Transport
{
    /**
     * {@inheritDoc}
     */
    public function send(string $method, string $url, array $headers, string $body, float $timeout, float $connectTimeout): HttpResponse
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new ConnectionException("Can not initialize curl for {$url}");
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $responseHeaders = [];

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($connectTimeout * 1000),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== '' || !in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($handle);
        if ($result === false) {
            $error = curl_error($handle);
            $code = curl_errno($handle);
            $exception = new ConnectionException("Request to {$url} failed: {$error}", $code);
            // no request bytes at all: it failed while resolving, connecting or in the TLS handshake
            throw curl_getinfo($handle, CURLINFO_REQUEST_SIZE) === 0 ? $exception->withNothingSent() : $exception;
        }

        return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $responseHeaders, (string) $result);
    }
}
