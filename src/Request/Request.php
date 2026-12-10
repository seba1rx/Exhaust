<?php

declare(strict_types=1);

namespace Exhaust\Request;

use Exhaust\Contracts\RequestBlueprint;
use Exhaust\Config\Config;
use Exhaust\Exceptions\HttpException;
use Exhaust\Logging\Log;
use Exhaust\Routing\AmbiguityDetector;
use Exhaust\Tools\CastingTool;
use League\Uri\Uri;
use League\Uri\Components\URLSearchParams;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Represents the current HTTP request.
 *
 * Hydrates itself from PHP superglobals ($_SERVER, $_REQUEST, php://input) on
 * construction, or from explicit values via Request::create() (tests, CLI).
 * Provides typed access to the payload, the raw body, headers, URI components
 * and uploaded files.
 *
 * Implements RequestBlueprint (which extends UrlBlueprint) and exposes a
 * toPsr7() adapter for interoperability with PSR-7 / PSR-15 middleware.
 */
class Request implements RequestBlueprint
{

    /**
     * Holds the query string parameters in an associative array
     * @var URLSearchParams
     */
    private $params;

    /**
     * Holds the request data received
     * @var \stdClass
     */
    public $payload;

    /**
     * Holds the detected IP address from the client that is requesting a resource
     * @var string
     */
    private $remoteAddress;

    /**
     * Holds the uri data.
     * @var \stdClass
     */
    public $uri;

    /**
     * The method used for the request
     * @var string
     */
    protected $method;

    /**
     * Holds the cookies
     * @var \stdClass
     */
    protected $cookies;

    /**
     * The type of request: Navigation, XHR or Fetch
     * @var RequestType
     */
    public RequestType $requestType;

    /**
     * According to config->request->ignore the
     * list of directories or path to be ignored
     * @var bool
     */
    public $shouldBeIgnored = false;

    /**
     * Server parameters this request was built from ($_SERVER by default)
     * @var array<string, mixed>
     */
    private array $server = [];

    /**
     * Form/query variables this request was built from ($_REQUEST by default)
     * @var array<string, mixed>
     */
    private array $requestVars = [];

    /**
     * The exact bytes received in the body, kept intact for signature checks
     * @var string
     */
    private string $rawBody = '';

    /**
     * Headers with lower-cased names
     * @var array<string, string>
     */
    private array $headers = [];

    /**
     * Correlation id of this request (X-Request-Id header or a random one)
     * @var string
     */
    private string $requestId = '';

    /**
     * The route matched by the router, null until routing happens
     * @var array<string, mixed>|null
     */
    public ?array $route = null;

    /**
     * Path parameters of the matched route, keyed by name
     * @var array<string, string>
     */
    public array $routeParams = [];

    /**
     * Values attached by middlewares (e.g. the resolved tenant or API client)
     * @var array<string, mixed>
     */
    public array $attributes = [];

    /**
     * request.legacy_null_as_empty_string: cast JSON null to '' like 1.0 did
     * @var bool
     */
    private readonly bool $legacyNullAsEmptyString;

    /**
     * request.text_fields: names (or "prefix*") whose strings are never cast
     * @var list<string>
     */
    private array $textFields = [];

    /**
     * Whether the 1.0 null cast was already reported for this request
     * @var bool
     */
    private bool $legacyNullReported = false;

    /**
     * Builds the request from explicit values, falling back to the superglobals.
     *
     * @param array|null $server server parameters, defaults to $_SERVER
     * @param string|null $rawBody body bytes, defaults to php://input
     * @param array|null $requestVars form/query variables, defaults to $_REQUEST
     */
    public function __construct(?array $server = null, ?string $rawBody = null, ?array $requestVars = null)
    {
        $this->server = $server ?? $_SERVER;
        $this->requestVars = $requestVars ?? $_REQUEST;
        $this->rawBody = $rawBody ?? (string) @file_get_contents('php://input');

        $this->payload = new \stdclass;
        $this->uri = new \stdclass;
        $this->headers = self::extractHeaders($this->server);
        $this->processUri();
        $this->setShouldBeIgnored();
        $this->textFields = array_values(array_filter((array) self::appConfig('request.text_fields', []), 'is_string'));
        $this->legacyNullAsEmptyString = (bool) self::appConfig('request.legacy_null_as_empty_string', false);
        $this->setPayload();
        $this->setRemoteAddress();
        $this->setRequestMethod();
        $this->setRequestType();
        $this->setRequestId();
    }

    /**
     * Builds a request without touching the superglobals (tests, CLI, simulated webhooks).
     *
     * Example:
     *   Request::create('POST', '/webhooks/uber', ['X-Signature' => $sig], '{"id":1}');
     *
     * @param string $method HTTP method
     * @param string $uri path with optional query string, or an absolute URL
     * @param array<string, string> $headers header name => value
     * @param string|array $body raw body, or an array that is JSON-encoded (and sets Content-Type)
     * @param array<string, mixed> $server extra server parameters (e.g. REMOTE_ADDR)
     * @return self the built request
     */
    public static function create(string $method, string $uri, array $headers = [], string|array $body = '', array $server = []): self
    {
        $parts = parse_url($uri) ?: [];
        $base = [
            'REQUEST_METHOD' => strtoupper($method),
            'REQUEST_URI' => ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''),
            'QUERY_STRING' => $parts['query'] ?? '',
            'HTTP_HOST' => $parts['host'] ?? 'localhost',
            'HTTPS' => ($parts['scheme'] ?? 'http') === 'https' ? 'on' : '',
            'SERVER_PORT' => $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80),
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        if (is_array($body)) {
            $body = (string) json_encode($body);
            $headers += ['Content-Type' => 'application/json'];
        }

        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', (string) $name));
            if (!in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $key = 'HTTP_' . $key;
            }
            $base[$key] = (string) $value;
        }

        $query = [];
        parse_str($parts['query'] ?? '', $query);

        return new self(array_merge($base, $server), $body, $query);
    }

    /**
     * Reads the request method from the server parameters
     *
     * @return void sets $this->method (GET when missing, e.g. in CLI)
     */
    private function setRequestMethod(): void
    {
        $this->method = strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    /**
     * Returns the request method
     *
     * @return string
     */
    public function getRequestMethod(): string
    {
        return $this->method;
    }

    /**
     * Implementation of the abstract class UrlInterface.
     * Process the URL query string
     *
     * @return void fills $this->uri and the query params
     */
    public function processUri(): void
    {
        $requestUri = Uri::fromServer($this->server);
        $query = $requestUri->getQuery();

        $this->uri->scheme = $requestUri->getScheme();
        $this->uri->host = $requestUri->getHost();
        $this->uri->path = $requestUri->getPath();
        $this->uri->string = $requestUri->toString();
        $this->uri->query = $query;

        // always initialized so getUriParam() never calls ->get() on null
        $this->identifyUriParams($query ?? "");
    }

    /**
     * The path split exactly as the router splits it. Use it instead of parse_url() to decide by
     * path: parse_url() reads `//api/v1/me` as a host named "api"
     *
     * @return list<string> empty for the root path
     */
    public function pathSegments(): array
    {
        return AmbiguityDetector::segments((string) $this->uri->path);
    }

    /**
     * Tells whether the path is under one of request.api_prefixes: no PHP session is started for it
     * and its errors (also 404 and 405) are JSON
     *
     * @return bool
     */
    public function isApiPath(): bool
    {
        foreach ((array) self::appConfig('request.api_prefixes', []) as $prefix) {
            $wanted = AmbiguityDetector::segments((string) $prefix);
            if ($wanted !== [] && array_slice($this->pathSegments(), 0, count($wanted)) === $wanted) {
                return true;
            }
        }
        return false;
    }

    /**
     * Implementation of the abstract class UrlInterface.
     * Wrapper function of League\Uri\Components\URLSearchParams::get().
     * Returns the value of the identified query string parameter
     *
     * @param string $paramName - the name of the parameter
     * @return mixed
     */
    public function getUriParam(string $paramName): mixed
    {
        return $this->params->get($paramName);
    }

    /**
     * Implementation of the abstract class UrlInterface.
     * Identifies the query string parameters and stores them in the local var $params
     * @param string $query
     * @return void stores the parsed params
     */
    public function identifyUriParams(string $query): void
    {
        $this->params = new URLSearchParams($query);
    }

    /**
     * Wrapper function of League\Uri\Components\URLSearchParams::getAll().
     * Returns an array of values if the query string contains one or more parameters with the same name but different value
     *
     * @param string $paramName
     * @return mixed
     */
    public function getAllUriParamWithName(string $paramName): mixed
    {
        return $this->params->getAll($paramName);
    }

    /**
     * Wrapper function of League\Uri\Components\URLSearchParams::has().
     * Returns true if param exists in the query string, false if not.
     *
     * @param string $paramName
     * @return bool
     */
    public function uriHasParam(string $paramName): bool
    {
        return $this->params->has($paramName);
    }

    /**
     * Wrapper function of League\Uri\Components\URLSearchParams::delete().
     * Removes the params from the uri that matches the $paramName
     *
     * @param string $paramName
     * @return void removes the param from the stored query
     */
    public function removeParamFromUri(string $paramName): void
    {
        $this->params->delete($paramName);
    }

    /**
     * Wrapper function of League\Uri\Components\URLSearchParams::sort().
     * Sorts the params identified from the URL
     *
     * @return void sorts the stored query params
     */
    public function sortUriParams(): void
    {
        $this->params->sort();
    }

    /**
     * Loads all body data parameters from
     * an array given or from the request body
     *
     * @param array|null $body explicit variables; defaults to the request variables
     * @return void fills $this->payload
     */
    public function setPayload(?array $body = null): void
    {
        $requestBody = is_array($body) ? $body : $this->requestVars;

        foreach ($requestBody as $var => $value) {
            $this->payload->{$var} = $this->castToDetectedType($value, (string) $var);
        }

        ## vars from raw body
        if ($this->rawBody === '') {
            return;
        }
        $raw_body_data = json_decode($this->rawBody, true);
        // a top-level JSON list has no field names: it stays available through json() only
        if (is_array($raw_body_data) && !array_is_list($raw_body_data)) {
            foreach ($raw_body_data as $key => $value) {
                $this->payload->$key = $this->castToDetectedType($value, (string) $key);
            }
        }
    }

    /**
     * Casts the value to the identified type (int, float, bool, string, null).
     *
     * Arrays are walked recursively so nested JSON structures (e.g. a list of
     * line items) keep their shape, with only their scalar leaves cast.
     * Objects are returned untouched. Numeric strings with leading zeros
     * (SKUs, phone numbers, external ids) are kept as strings.
     * null stays null, unless request.legacy_null_as_empty_string brings back
     * the 1.0 cast to '' (at any depth).
     * Strings of a field named in request.text_fields are kept as sent.
     *
     * @param mixed $value
     * @param string $field name the value was sent under; list items keep the name of their list
     * @return mixed the cast scalar, the recursively cast array, or the original object
     */
    private function castToDetectedType(mixed $value, string $field): mixed
    {
        if (is_array($value)) {
            $cast = [];
            foreach ($value as $key => $item) {
                $cast[$key] = $this->castToDetectedType($item, is_int($key) ? $field : $key);
            }
            return $cast;
        }

        if (is_string($value) && $this->isTextField($field)) {
            return $value;
        }

        if ($value === null && $this->legacyNullAsEmptyString) {
            $this->reportLegacyNull();
            return '';
        }

        return CastingTool::castToDetectedType($value);
    }

    /**
     * Tells whether request.text_fields declares this field name, exactly or by a "prefix*" entry.
     *
     * @param string $field field name
     * @return bool
     */
    private function isTextField(string $field): bool
    {
        foreach ($this->textFields as $declared) {
            if (str_ends_with($declared, '*') ? str_starts_with($field, substr($declared, 0, -1)) : $field === $declared) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the value of a var from the payload property.
     *
     * @param string $var
     * @return mixed the value, or false when the var does not exist
     */
    public function getFomPayload(string $var): mixed
    {
        if (property_exists($this->payload, $var)) {
            return $this->payload->{$var};
        }
        return false;
    }

    /**
     * Fills payload property with array
     *
     * @param array|\stdClass $payload_data
     * @return void replaces the payload
     */
    public function fillPayload(array|\stdClass $payload_data): void
    {
        $this->payload = $payload_data;
    }

    /**
     * Set a value in the payload property.
     *
     * @param string $var
     * @param mixed $value
     * @return void stores the cast value in the payload
     */
    public function setToPayload(string $var, mixed $value): void
    {
        $this->payload->{$var} = $this->castToDetectedType($value, $var);
    }

    /**
     * Returns the payload as an associative array
     *
     * @return array
     */
    public function payloadAsArray(): array
    {
        return $this->toArray($this->payload);
    }

    /**
     * Returns the body exactly as received, byte for byte.
     *
     * Use it for HMAC signature validation: the parsed payload is cast and
     * re-ordered, so it can never reproduce the signed bytes.
     *
     * @return string the raw body ('' when there is none)
     */
    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /**
     * Decodes the raw body as JSON.
     *
     * @return array the decoded object or list ([] for an empty body)
     * @throws HttpException 400 when the body is not valid JSON or not an object/list
     */
    public function json(): array
    {
        if (trim($this->rawBody) === '') {
            return [];
        }

        try {
            $data = json_decode($this->rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new HttpException(400, 'Invalid JSON body: ' . $e->getMessage(), previous: $e);
        }

        if (!is_array($data)) {
            throw new HttpException(400, 'JSON body must be an object or an array');
        }

        return $data;
    }

    /**
     * Returns a field as it was sent, without the payload casting: from the JSON body
     * (decoded, keeping its JSON type) or, failing that, from the form/query variables.
     *
     * Use it for passwords, usernames and codes that must not turn "007" into 7,
     * "1.50" into 1.5 or "TRUE" into true.
     *
     * @param string $key top-level field name
     * @param mixed $default value when the field is missing
     * @return mixed
     */
    public function input(string $key, mixed $default = null): mixed
    {
        $json = trim($this->rawBody) === '' ? null : json_decode($this->rawBody, true);
        if (is_array($json) && !array_is_list($json) && array_key_exists($key, $json)) {
            return $json[$key];
        }
        return array_key_exists($key, $this->requestVars) ? $this->requestVars[$key] : $default;
    }

    /**
     * Returns a field as the exact string that was sent, or null when it is missing or not a string.
     *
     * @param string $key top-level field name
     * @return string|null
     */
    public function rawString(string $key): ?string
    {
        $value = $this->input($key);
        return is_string($value) ? $value : null;
    }

    /**
     * Returns the client address, reading X-Forwarded-For only behind request.trusted_proxies.
     *
     * @return string see Http\ClientIp::of()
     */
    public function clientIp(): string
    {
        return \Exhaust\Http\ClientIp::of($this);
    }

    /**
     * Returns all headers with lower-cased names.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Returns a header value, matching the name case-insensitively.
     *
     * @param string $name header name, e.g. 'X-Signature'
     * @param string|null $default value returned when the header is missing
     * @return string|null
     */
    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * Tells whether a header is present.
     *
     * @param string $name header name (case-insensitive)
     * @return bool
     */
    public function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }

    /**
     * Returns the token of an "Authorization: Bearer <token>" header.
     *
     * @return string|null null when there is no bearer token
     */
    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization', '');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim((string) $auth), $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Tells whether the client expects a JSON answer (Accept or Content-Type mention json).
     *
     * @return bool
     */
    public function wantsJson(): bool
    {
        return str_contains(strtolower($this->header('accept', '')), 'json')
            || str_contains(strtolower($this->header('content-type', '')), 'json');
    }

    /**
     * Returns the correlation id of this request.
     *
     * @return string the X-Request-Id received, or a random id generated for this request
     */
    public function id(): string
    {
        return $this->requestId;
    }

    /**
     * Returns a path parameter of the matched route.
     *
     * @param string $name parameter name as declared in the route ({id} → 'id')
     * @param string|null $default value returned when the parameter does not exist
     * @return string|null
     */
    public function routeParam(string $name, ?string $default = null): ?string
    {
        return $this->routeParams[$name] ?? $default;
    }

    /**
     * Returns the type of the matched route: 'spa', 'api' or 'raw'.
     *
     * @return string 'spa' when no route matched yet
     */
    public function routeType(): string
    {
        return $this->route['type'] ?? 'spa';
    }

    /**
     * Tells whether the matched route is dispatched straight to its controller (api or raw).
     *
     * @return bool
     */
    public function isApiRoute(): bool
    {
        return in_array($this->routeType(), ['api', 'raw'], true);
    }

    /**
     * Determines if request has uploaded files
     *
     * @return bool
     */
    public function hasUpload(): bool
    {
        if (!$_FILES) {
            return false;
        }

        foreach ($_FILES as $value) {
            $tmp = $value['tmp_name'] ?? '';
            if (is_array($tmp) ? !empty(array_filter($tmp)) : $tmp !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Takes an array or stdClass object and casts it to array
     *
     * @param array|\stdClass $var
     * @return array
     */
    public function toArray(array|\stdClass $var): array
    {
        return json_decode(json_encode($var), true);
    }

    /**
     * Takes an array or stdClass object and casts it to object
     *
     * @param array|\stdClass $var
     * @return object
     */
    public function toObject(array|\stdClass $var): object
    {
        $decoded = json_decode(json_encode($var));
        // a list (or an empty array) decodes back to an array
        return is_object($decoded) ? $decoded : (object) $decoded;
    }

    /**
     * Gets the data in the payload and returns it as an array, keeps the payload intact
     * @return array
     */
    public function payloadToArray()
    {
        return $this->toArray($this->payload);
    }

    /**
     * Sets the remote address from the client in a property of this class.
     *
     * @see https://stackoverflow.com/questions/44085102/php-most-accurate-safe-way-to-get-real-user-ip-address-in-2017
     * @return void stores REMOTE_ADDR
     */
    private function setRemoteAddress(): void
    {
        $this->remoteAddress = (string) ($this->server['REMOTE_ADDR'] ?? '');
    }

    /**
     * Gets the value of the remote address property
     *
     * @return string
     */
    public function getRemoteAddress(): string
    {
        return $this->remoteAddress;
    }

    /**
     * Sets the request type based on the X-Requested-With header.
     * Fetch requests must send the header manually: X-Requested-With: fetch
     * @return void stores the detected RequestType
     */
    private function setRequestType(): void
    {
        $xRequestedWith = strtolower($this->header('x-requested-with', ''));

        $this->requestType = match(true) {
            $xRequestedWith === 'xmlhttprequest' => RequestType::XHR,
            $xRequestedWith === 'fetch'          => RequestType::Fetch,
            default                              => RequestType::Navigation,
        };
    }

    /**
     * Takes the X-Request-Id header when it looks safe, otherwise generates one.
     *
     * @return void stores the request id
     */
    private function setRequestId(): void
    {
        $received = (string) $this->header('x-request-id', '');
        $this->requestId = preg_match('/^[A-Za-z0-9._\-]{1,128}$/D', $received)
            ? $received
            : bin2hex(random_bytes(8));
    }

    /**
     * Returns true if the request was made asynchronously (XHR or Fetch)
     *
     * @return bool
     */
    public function isAsync(): bool
    {
        return $this->requestType !== RequestType::Navigation;
    }

    /**
     * Returns true if the request is a regular browser navigation
     *
     * @return bool
     */
    public function isNavigation(): bool
    {
        return $this->requestType === RequestType::Navigation;
    }

    /**
     * Converts this request into a PSR-7 ServerRequestInterface object.
     *
     * The conversion is on-demand and read-only: the returned object is an
     * immutable PSR-7 view of the current request state, suitable for passing
     * to PSR-15 middleware that expects a ServerRequestInterface.
     *
     * The caller must supply a PSR-17 ServerRequestFactoryInterface. Any
     * PSR-17-compliant library works (e.g. nyholm/psr7, guzzlehttp/psr7).
     *
     * Example:
     *   $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
     *   $psr7 = app()->request->toPsr7($factory);
     *   $response = $someMiddleware->process($psr7, $handler);
     *
     * @param ServerRequestFactoryInterface $factory PSR-17 factory used to build the object.
     * @return ServerRequestInterface
     */
    public function toPsr7(ServerRequestFactoryInterface $factory): ServerRequestInterface
    {
        $psr7 = $factory->createServerRequest(
            method: $this->method,
            uri: $this->uri->string,
            serverParams: $this->server,
        );

        foreach ($this->headers as $name => $value) {
            $psr7 = $psr7->withHeader($name, $value);
        }

        if (!empty($this->uri->query)) {
            \parse_str($this->uri->query, $queryParams);
            $psr7 = $psr7->withQueryParams($queryParams);
        }

        if (!empty($_COOKIE)) {
            $psr7 = $psr7->withCookieParams($_COOKIE);
        }

        $psr7 = $psr7->withParsedBody($this->payloadAsArray());

        return $psr7;
    }

    /**
     * Evaluates if the current request starts with a path that is marked as
     * ignorable in conf->request->ignore.
     *
     * Entries are compared by whole segments with the start of the path:
     * '/assets', 'assets/' and 'assets' ignore /assets and /assets/x.js but
     * not /assetsx; 'assets/vendor' ignores /assets/vendor/a.js only.
     *
     * @return void sets $this->shouldBeIgnored
     */
    private function setShouldBeIgnored(): void
    {
        $path = trim((string) $this->uri->path, "/");
        if ($path === '') {
            return;
        }

        $segments = explode("/", $path);
        foreach ((array) self::appConfig('request.ignore', []) as $entry) {
            $prefix = trim((string) $entry, "/");
            // '' would ignore every path; whole segments only, so 'assets' does not catch '/assetsx'
            if ($prefix !== '' && array_slice($segments, 0, substr_count($prefix, '/') + 1) === explode('/', $prefix)) {
                $this->shouldBeIgnored = true;
                return;
            }
        }
    }

    /**
     * Logs once per request, in debug, that the 1.0 null cast is still on.
     *
     * @return void a deprecation warning is logged the first time
     */
    private function reportLegacyNull(): void
    {
        if ($this->legacyNullReported || !self::appConfig('debug.backend', false)) {
            return;
        }
        $this->legacyNullReported = true;
        Log::warning('Deprecated: request.legacy_null_as_empty_string turned a JSON null into an empty string; read nulls explicitly and turn the flag off before 2.0', [
            'path' => (string) $this->uri->path,
        ]);
    }

    /**
     * Reads a value of the app config, tolerating an app that is not bootstrapped (tests, CLI).
     *
     * @param string $key dot-notation key
     * @param mixed $default
     * @return mixed
     */
    private static function appConfig(string $key, mixed $default): mixed
    {
        if (!function_exists('app')) {
            return $default;
        }

        try {
            return Config::get(app()->conf, $key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    /**
     * Collects the headers from server parameters, lower-casing their names.
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function extractHeaders(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = (string) $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $headers[strtolower(str_replace('_', '-', (string) $key))] = (string) $value;
            }
        }

        // Apache with CGI/FastCGI hides Authorization from HTTP_*
        if (!isset($headers['authorization'])) {
            $auth = $server['REDIRECT_HTTP_AUTHORIZATION'] ?? $server['Authorization'] ?? null;
            if (is_string($auth) && $auth !== '') {
                $headers['authorization'] = $auth;
            }
        }

        return $headers;
    }
}
