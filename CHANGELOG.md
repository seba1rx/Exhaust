# Changelog

## 1.1.0 (2026-11-28)

Built from the problems found while building Vesubio Delivery (server-to-server integration with Uber Eats, PedidosYa and Rappi).

### Added

- **api / raw routes** (`->api()`, `->raw()`, groups with `prefix`, `type`, `middleware`, `as`): always dispatched to the controller, with no `X-Requested-With` needed. Also short aliases `get/post/put/patch/delete` and PATCH support.
- **`Exhaust\Response\Response`** (`json`, `text`, `html`, `noContent`, `redirect`, `error`) returned from controllers. `HttpException` sets the status, headers and details of an error.
- **Request**: `rawBody()`, `json()`, `header()`, `headers()`, `bearerToken()`, `wantsJson()`, `id()`, `routeParam()`, `attributes`, and `Request::create()` to build a request without superglobals.
- **Route middleware pipeline** (`RouteMiddlewareBlueprint`) with `ApiToken`, `HmacSignature`, `RateLimit`, `IpAllowlist` and `Idempotent`.
- **Errors on api/raw routes** render as JSON (`{error, code, request_id}`) or text with the right status.
- **Queues**: `Job`, `Queue`, `DatabaseQueue`, `MemoryQueue`, `Worker` (signals, timeouts, backoff, failed jobs) and idempotency stores.
- **Console** (`bin/engeen`, `Kernel::fromConfig()`): queue, schedule, migrate, make, route, config and tenancy commands.
- **Migrations** with Illuminate's Migrator (`Exhaust\DB\Migrations\Migration`).
- **Scheduler** with cron expressions, timezones, `when()` and `withoutOverlapping()`.
- **HTTP client** with retries, Retry-After, OAuth2 client credentials, redacted logging and `Http::fake()`. Also `DriverManager`.
- **Multitenancy**: `Tenant`, `BelongsToTenant`, `ResolveTenant` and `tenancy:audit`.
- **Encryption**: `Crypt` (AES-256-GCM with key rotation), `Encrypted` / `EncryptedArray` casts, `Redactor`.
- **Env and config**: `Env::load()` with required variables, `config()` helper, `config:cache`.
- **Logging**: `JsonLogger`, `Log` channels, `LogContext` (request id, tenant), `AuditLog`.
- **Health**: built-in `/health` and `/ready` with registered checks.
- **Headless mode** (`"headless" => true`).
- **Cache**: `CacheBlueprint`, `FileCache`, `ArrayCache`.
- **Testing**: `InteractsWithHttp`, `TestResponse`, `InteractsWithDatabase`.
- **Stubs**: `bin/engeen`, `config/console.php`, Docker (`Dockerfile`, `entrypoint.sh`, `supervisord.conf`).
- New dependency: `vlucas/phpdotenv` (illuminate's `env()` helper failed without it).

### Fixed (the patches Vesubio applied after every `composer install`)

- Template facades and the 500 page are resolved from the app root (`Support\Paths`) instead of `vendor/`.
- `App::init()` no longer loads routes from a path inside the package.
- The router compares every literal segment (it only compared the first one) and passes path params to controllers.
- Query params are always initialized (`getUriParam()` no longer fails without a query string).
- Dialog `icon` is accepted by `Commands::validateCommands()`.
- `CastingTool::arrayToObject([])` returns an object.
- `conf->request->ignore` checks every entry (it stopped after the first) and matches single-segment paths.
- `TxtLog` no longer fails to load.

### Changed — check when upgrading

- **Payload casting**:
  - `"FALSE"` is now `false` (it was `true`).
  - Numeric strings with leading zeros (`"007"`), and integers too big for PHP, stay strings.
  - `"42"` is now `int 42` (it was `float 42.0`).
  - JSON `null` stays `null` and booleans stay booleans (they were cast to `""` and `"1"`).
  - Nested arrays keep their structure (v1.0.5).
- **Unknown paths**: a POST or a JSON client on an unknown path gets a 404 response instead of the main template. A known path with the wrong method gets a 405. XHR requests still go to `App\Controllers\NotFound`, which is now optional.
- **`Router::direct()`** may return a `Response`. `App::run()` sends it.
- **Controllers** receive path params before the payload: `show($id, array $payload)`.
- **New routes**: `/health` and `/ready` exist unless the app already defines those paths. Disable them with `"health" => ["enabled" => false]`.
