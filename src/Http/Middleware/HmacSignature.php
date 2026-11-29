<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Request\Request;

/**
 * Verifies an HMAC signature of the raw request body (webhooks).
 *
 * The secret can be fixed or resolved per request, so each store/company can
 * have its own:
 *
 *   new HmacSignature(
 *       secret: fn (Request $r) => Store::byPlatformId($r->json()['store_id'])?->webhook_secret,
 *       header: 'X-Uber-Signature',
 *   )
 *
 * Optional replay protection: with $timestampHeader set, the signed message is
 * "<timestamp>.<body>" and requests older than $tolerance seconds are rejected.
 */
class HmacSignature implements RouteMiddlewareBlueprint
{
    /**
     * @param string|\Closure(Request): (string|null) $secret the shared secret, or a resolver (null = unknown sender)
     * @param string $header header carrying the signature
     * @param string $algorithm any hash_hmac algorithm (sha256, sha1, sha512...)
     * @param string $encoding 'hex' or 'base64'
     * @param string $prefix prefix to strip from the header value, e.g. 'sha256='
     * @param string|null $timestampHeader header with the unix time included in the signature
     * @param int $tolerance max age in seconds when $timestampHeader is used
     */
    public function __construct(
        private readonly string|\Closure $secret,
        private readonly string $header = 'X-Signature',
        private readonly string $algorithm = 'sha256',
        private readonly string $encoding = 'hex',
        private readonly string $prefix = '',
        private readonly ?string $timestampHeader = null,
        private readonly int $tolerance = 300,
    ) {
        if (!in_array($algorithm, hash_hmac_algos(), true)) {
            throw new \InvalidArgumentException("Unsupported HMAC algorithm '{$algorithm}'");
        }
        if (!in_array($encoding, ['hex', 'base64'], true)) {
            throw new \InvalidArgumentException("Signature encoding must be 'hex' or 'base64'");
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnauthorizedHttpException 401 when the signature is missing, wrong or expired
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $received = (string) $request->header($this->header, '');
        if ($this->prefix !== '' && str_starts_with($received, $this->prefix)) {
            $received = substr($received, strlen($this->prefix));
        }
        if ($received === '') {
            throw new UnauthorizedHttpException(null, 'Missing signature');
        }

        $secret = $this->secret instanceof \Closure ? ($this->secret)($request) : $this->secret;
        if (!is_string($secret) || $secret === '') {
            throw new UnauthorizedHttpException(null, 'Unknown sender');
        }

        $message = $request->rawBody();
        if ($this->timestampHeader !== null) {
            $timestamp = (string) $request->header($this->timestampHeader, '');
            if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $this->tolerance) {
                throw new UnauthorizedHttpException(null, 'Signature timestamp missing or expired');
            }
            $message = $timestamp . '.' . $message;
        }

        if (!hash_equals($this->sign($message, $secret), $received)) {
            throw new UnauthorizedHttpException(null, 'Invalid signature');
        }

        return $next($request);
    }

    /**
     * Computes the signature the sender should have sent.
     *
     * @param string $message signed bytes
     * @param string $secret
     * @return string encoded signature
     */
    public function sign(string $message, string $secret): string
    {
        $raw = hash_hmac($this->algorithm, $message, $secret, true);
        return $this->encoding === 'hex' ? bin2hex($raw) : base64_encode($raw);
    }
}
