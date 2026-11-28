<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Factory of HttpClient instances sharing one transport.
 *
 *   $client = Http::client()->baseUrl('https://api.example.com')->retry(2);
 *
 *   // tests
 *   $fake = Http::fake(['https://api.example.com/*' => new HttpResponse(200, [], '{"ok":true}')]);
 */
final class Http
{
    /**
     * Transport used by new clients
     * @var Transport|null
     */
    private static ?Transport $transport = null;

    /**
     * Creates a client.
     *
     * @return HttpClient
     */
    public static function client(): HttpClient
    {
        return new HttpClient(self::$transport ??= new CurlTransport());
    }

    /**
     * Makes every new client answer from stubs instead of the network.
     *
     * @param array<string, HttpResponse|callable|array<int, HttpResponse|callable>> $stubs see FakeTransport
     * @return FakeTransport to inspect the recorded requests
     */
    public static function fake(array $stubs = []): FakeTransport
    {
        $fake = new FakeTransport($stubs);
        self::$transport = $fake;
        return $fake;
    }

    /**
     * Sets the transport (null = real curl transport).
     *
     * @param Transport|null $transport
     * @return void new clients use it from now on
     */
    public static function useTransport(?Transport $transport): void
    {
        self::$transport = $transport;
    }
}
