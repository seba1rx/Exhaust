<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\App;
use Exhaust\Contracts\ReplayableIdempotencyBlueprint;
use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\HttpException;
use Exhaust\Exceptions\LogicException;
use Exhaust\Idempotency\Idempotency;
use Exhaust\Request\Request;
use Exhaust\Response\Commands;
use Exhaust\Response\Response;

/**
 * Runs an operation once per key and answers every retry with the response of that run, so a client
 * that lost it (timeout) still gets the result.
 *
 *   ->middleware('idempotent-replay:Idempotency-Key')           // key from a header
 *   ->middleware('idempotent-replay:Idempotency-Key,86400,300') // remembered 1 day, pending 5 min
 *   new IdempotentReplay(fn (Request $r) => $r->json()['event_id'] ?? null)
 *
 * - A replay carries `Idempotent-Replayed: true`.
 * - 409 (`idempotency_in_progress`) while the first attempt still runs.
 * - 422 (`idempotency_key_reused`) when a header key arrives with another method, path, query or body.
 * - When the operation throws or answers 5xx the key is released and the retry runs it again.
 * - When it ran but its answer can not be built (invalid commands), the key stays taken: retries get
 *   409 for the pending ttl, instead of running it twice.
 *
 * Keys are separate for each tenant, provided the tenant is already set when this middleware runs:
 * list it AFTER ResolveTenant, or two companies share their keys and responses. They are not separate
 * for each user or API client: a client must send unguessable keys (a UUID). An attempt killed half-way (fatal error, server restart) stays
 * "in progress" for $pendingTtl seconds, by default the whole $ttl: a shorter one lets a retry run
 * again, also while a very slow first attempt is still alive.
 */
class IdempotentReplay implements RouteMiddlewareBlueprint
{
    /** Response headers stored and replayed: never cookies */
    private const REPLAYED_HEADERS = ['content-type', 'content-disposition', 'content-language', 'cache-control', 'etag', 'location'];

    /**
     * @param string|\Closure(Request): (string|null) $key header name, or a resolver of the key
     * @param int $ttl seconds the response is remembered
     * @param int|null $pendingTtl seconds an unfinished attempt blocks the key; null for $ttl
     * @param ReplayableIdempotencyBlueprint|null $store defaults to Idempotency::store()
     */
    public function __construct(
        private readonly string|\Closure $key,
        private readonly int $ttl = Idempotency::DEFAULT_TTL,
        private readonly ?int $pendingTtl = null,
        private readonly ?ReplayableIdempotencyBlueprint $store = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $key = $this->key instanceof \Closure ? ($this->key)($request) : $request->header($this->key);
        if ($key === null || $key === '') {
            return $next($request);
        }

        $store = $this->store ?? Idempotency::store();
        if (!$store instanceof ReplayableIdempotencyBlueprint) {
            throw new LogicException($store::class . ' can not keep responses: implement ' . ReplayableIdempotencyBlueprint::class);
        }
        $scoped = Idempotency::scope($request, 'replay:' . $key);
        // a resolver names an event (webhooks): its redeliveries may differ in timestamps
        $fingerprint = $this->key instanceof \Closure ? null : self::fingerprint($request);
        $pending = $this->pendingTtl ?? $this->ttl;

        if (!$store->claim($scoped, $pending)) {
            return self::answerRetry($store->recall($scoped), $fingerprint);
        }

        try {
            $store->remember($scoped, ['fingerprint' => $fingerprint], $pending);
            $result = $next($request);
        } catch (\Throwable $e) {
            $store->release($scoped);
            throw $e;
        }

        // from here on the operation happened: if its answer can not be built, the key stays taken
        $response = self::responseFrom($result, $request);

        if ($response->getStatus() >= 500) {
            $store->release($scoped);
            return $response;
        }

        try {
            $store->remember($scoped, ['fingerprint' => $fingerprint] + self::record($response), $this->ttl);
        } catch (\Throwable $e) {
            // the operation already happened: answer it, and keep the key so it does not run again
            ErrorResponder::report($e, $request);
        }

        return $response;
    }

    /**
     * Answers a delivery whose key is already taken.
     *
     * @param array<string, mixed>|null $record what the first attempt left
     * @param string|null $fingerprint of this delivery
     * @return Response the stored response
     * @throws HttpException 409 while the first attempt runs, 422 when the request differs
     */
    private static function answerRetry(?array $record, ?string $fingerprint): Response
    {
        $first = $record['fingerprint'] ?? null;
        if ($first !== null && $fingerprint !== null && !hash_equals($first, $fingerprint)) {
            throw new HttpException(422, 'This idempotency key was used for a different request')->withErrorCode('idempotency_key_reused');
        }
        if (!isset($record['status'])) {
            throw new HttpException(409, 'A request with this idempotency key is still being processed', ['Retry-After' => '1'])
                ->withErrorCode('idempotency_in_progress');
        }

        $response = new Response((string) base64_decode((string) $record['body']), (int) $record['status'], (array) $record['headers']);

        return $response->header('Idempotent-Replayed', 'true');
    }

    /**
     * The response the framework would send for what the controller returned.
     *
     * @param mixed $result
     * @param Request $request
     * @return Response
     */
    private static function responseFrom(mixed $result, Request $request): Response
    {
        if (is_array($result) && !App::getInstance()->isHeadless() && !$request->isApiRoute() && $request->isAsync()) {
            return Response::json((object) Commands::validateCommands($result), 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return App::toResponse($result);
    }

    /**
     * What is stored of a response.
     *
     * @param Response $response
     * @return array<string, mixed>
     */
    private static function record(Response $response): array
    {
        $headers = array_filter(
            $response->getHeaders(),
            static fn (string $name): bool => in_array(strtolower($name), self::REPLAYED_HEADERS, true),
            ARRAY_FILTER_USE_KEY,
        );

        return ['status' => $response->getStatus(), 'headers' => $headers, 'body' => base64_encode($response->getBody())];
    }

    /**
     * Identifies what was asked, to refuse a key reused for something else.
     *
     * @param Request $request
     * @return string sha256
     */
    private static function fingerprint(Request $request): string
    {
        $content = $request->rawBody();
        if ($content === '') {
            // multipart bodies are not readable from php://input: use the parsed fields and files
            $files = $_FILES;
            array_walk_recursive($files, static function (mixed &$value): void {
                if (is_string($value) && is_uploaded_file($value)) {
                    $value = hash_file('sha256', $value);
                }
            });
            $content = serialize([$request->payloadAsArray(), $files]);
        }

        return hash('sha256', implode("\0", [$request->getRequestMethod(), (string) $request->uri->path, (string) $request->uri->query, $content]));
    }
}
