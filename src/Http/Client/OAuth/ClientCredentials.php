<?php

declare(strict_types=1);

namespace Exhaust\Http\Client\OAuth;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\CacheBlueprint;
use Exhaust\Http\Client\Http;
use Exhaust\Http\Client\HttpClient;

/**
 * OAuth 2.0 client_credentials token provider with caching.
 *
 * The token is cached until shortly before it expires; when it must be
 * renewed, a lock makes only one process call the token endpoint while the
 * others wait for the new token.
 *
 *   $tokens = new ClientCredentials(
 *       tokenUrl: 'https://auth.uber.com/oauth/v2/token',
 *       clientId: $store->uber_client_id,
 *       clientSecret: $store->uber_client_secret,
 *       scope: 'eats.store eats.order',
 *       cacheKey: "uber:{$store->id}",
 *   );
 *   Http::client()->withOAuth($tokens)->get(...);
 */
class ClientCredentials
{
    /**
     * @param string $tokenUrl token endpoint
     * @param string $clientId
     * @param string $clientSecret
     * @param string|null $scope space-separated scopes
     * @param string|null $cacheKey distinguishes tokens of different stores/apps; defaults to a hash of url+client id
     * @param int $leeway seconds before expiry when the token is renewed
     * @param bool $basicAuth send credentials as HTTP Basic (true) or in the form body (false)
     * @param array<string, string> $extraParams extra form fields (e.g. 'audience')
     * @param CacheBlueprint|null $cache defaults to Cache::store()
     * @param HttpClient|null $http client for the token request; defaults to Http::client()
     */
    public function __construct(
        private readonly string $tokenUrl,
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        private readonly ?string $scope = null,
        private readonly ?string $cacheKey = null,
        private readonly int $leeway = 60,
        private readonly bool $basicAuth = false,
        private readonly array $extraParams = [],
        private readonly ?CacheBlueprint $cache = null,
        private readonly ?HttpClient $http = null,
    ) {
    }

    /**
     * Returns a valid access token, fetching a new one when needed.
     *
     * @return string
     * @throws OAuthException when the token endpoint fails
     */
    public function token(): string
    {
        $cache = $this->cache ?? Cache::store();
        $key = $this->key();

        $cached = $cache->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $lockKey = $key . ':lock';
        $deadline = microtime(true) + 10;
        while (!$cache->add($lockKey, getmypid(), 15)) {
            // another process is renewing: wait for its token
            usleep(100_000);
            $cached = $cache->get($key);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
            if (microtime(true) > $deadline) {
                break;
            }
        }

        try {
            [$token, $expiresIn] = $this->fetch();
            $cache->set($key, $token, max(1, $expiresIn - $this->leeway));
            return $token;
        } finally {
            $cache->delete($lockKey);
        }
    }

    /**
     * Drops the cached token (e.g. after a 401).
     *
     * @return void the next token() call fetches a new one
     */
    public function invalidate(): void
    {
        ($this->cache ?? Cache::store())->delete($this->key());
    }

    /**
     * Calls the token endpoint.
     *
     * @return array{0: string, 1: int} token and lifetime in seconds
     * @throws OAuthException
     */
    private function fetch(): array
    {
        $form = ['grant_type' => 'client_credentials'] + $this->extraParams;
        if ($this->scope !== null && $this->scope !== '') {
            $form['scope'] = $this->scope;
        }

        $http = ($this->http ?? Http::client())->asForm();
        if ($this->basicAuth) {
            $http = $http->withHeaders(['Authorization' => 'Basic ' . base64_encode(rawurlencode($this->clientId) . ':' . rawurlencode($this->clientSecret))]);
        } else {
            $form += ['client_id' => $this->clientId, 'client_secret' => $this->clientSecret];
        }

        $response = $http->post($this->tokenUrl, $form);
        $token = $response->json('access_token');
        if (!$response->successful() || !is_string($token) || $token === '') {
            throw new OAuthException("Token request to {$this->tokenUrl} failed with status {$response->status()}: " . mb_strimwidth($response->body(), 0, 300, '…'));
        }

        return [$token, (int) ($response->json('expires_in') ?? 3600)];
    }

    /**
     * Cache key of this provider's token.
     *
     * @return string
     */
    private function key(): string
    {
        return 'oauth:' . ($this->cacheKey ?? sha1($this->tokenUrl . '|' . $this->clientId . '|' . $this->scope));
    }
}
