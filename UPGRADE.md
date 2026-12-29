# Upgrade guide

Checklists for apps that consume `seba1rx/exhaust`. Details of each change are in [CHANGELOG.md](CHANGELOG.md).

## 1.9.1 → 1.10.0

- [ ] `composer update seba1rx/exhaust` and copy the new `resources/js/engeen.js` to `public/`.
- [ ] With `seba1rx/tabmanager`: load its client before the first `Engeen.request`. SPA requests now carry `X-TabManager-TabId`; check that per-tab data that was "shared" by accident is not something the app relied on, and that a proxy or WAF does not drop the header.
- [ ] Websocket or other after-response work: register it with `app()->onTerminate()`. Once a hook exists, nothing after `app()->run()` in `public/index.php` may write to `$_SESSION` or print.

## 1.9.0 → 1.9.1

- [ ] `composer update seba1rx/exhaust` and publish the new `resources/js/engeen.js` in the app (the fix is in the client).
- [ ] Code that calls `Engeen.executeCommands(response)` directly (not through `Engeen.request.send`/`.get`/`.post`/etc. — e.g. to handle a push channel message or a plain `fetch()` response) and expects it to close a loading dialog it opened itself: pass `true` as the third argument, `Engeen.executeCommands(response, allowed, true)`.

## 1.8.0 → 1.9.0

- [ ] Queue jobs that call `beginTransaction()` must commit or roll back before returning: the worker now rolls an open transaction back and fails the attempt. `DB::transaction()` needs no change.
- [ ] If jobs change database session settings (row level security), consider `queue:work --fresh-connection`. It does not reset persistent PDO connections.

## 1.7.0 → 1.8.0

- [ ] `composer update seba1rx/exhaust`.
- [ ] Models used as a parent by `ScopedViaParent` with a text primary key (UUID, code): declare `protected $keyType = 'string';`. Without it their keys are now refused.
- [ ] Apps with such text keys: check whether the flaw could have been used. A child table has no tenant column, so a bad row can not be told apart by itself; what made it possible is a parent whose key is all digits (`victim`) while another tenant has a key with the same numeric value (`other`). Without such a pair nothing could happen; with one, review the child rows under `victim`:

  ```sql
  -- parents(code, tenant_id): use your parent table and columns
  SELECT victim.code, victim.tenant_id, other.code, other.tenant_id
  FROM parents victim
  JOIN parents other ON other.tenant_id <> victim.tenant_id AND other.code + 0 = victim.code + 0
  WHERE victim.code REGEXP '^[0-9]+$';
  ```

## 1.6.1 → 1.7.0

- [ ] `composer update seba1rx/exhaust -W` (it brings `seba1rx/sessionadmin` 3.1.0) and publish the new `resources/js/engeen.js` in the app (the `assignValue` fix is in the client).
- [ ] Search the app for `assignValue(`: names must be plain identifiers or dotted paths (`config.theme`). `items[0]` or an expression is no longer evaluated.
- [ ] Code that listens to a push channel (websocket, SSE) and calls `Engeen.executeCommands(message)`: pass the allowed list, e.g. `Engeen.executeCommands(message, ['html', 'toast', 'log'])`. The list filters names only: `html` and `toast` still render HTML, so escape user values on the server.

## 1.5.2 → 1.6.0

- [ ] `composer update seba1rx/exhaust`. Apps without tenants have nothing else to do.
- [ ] Code that writes through `$model->relation()->newPivotStatement()` on a tenant model: the owning model must be the current tenant's.

## 1.5.1 → 1.5.2

- [ ] `composer update seba1rx/exhaust`. Nothing to change.

## 1.5.0 → 1.5.1

- [ ] `composer update seba1rx/exhaust` and, if you cache routes, `php bin/engeen route:cache`. That changes the default names, so idempotency keys already claimed on unnamed routes are forgotten: do it when no redelivery is pending.
- [ ] `throttle` now limits the routes declared without `->name()`: review their limits.
- [ ] Give a name to the routes that use `idempotent` or `idempotent-replay`: the default name follows the path, so changing the path forgets the keys.

## 1.4.1 → 1.5.0

- [ ] `composer update seba1rx/exhaust`.
- [ ] Check that the `charset` of your database environments is `utf8mb4`: `DatabaseHandler` uses it now.
- [ ] Multitenant apps using `Idempotent`: keys now carry the tenant, so a redelivery of an event processed just before the deploy runs again. Deploy when no redelivery is pending, or make the operation tolerate it.
- [ ] Run `php bin/engeen route:check`: it now fails on middlewares that can not be built. Aliases registered with `Pipeline::alias()` must be in `bootstrap.php`.
- [ ] To use `IdempotentReplay` with the database store, call `DatabaseIdempotencyStore::createTable($this->schema())` from a new migration: it adds the `record` column.
- [ ] Optional, API paths: add `'api_prefixes' => ['/api/']` to the `request` section and, in your own `bootstrap.php`, start the session only `if (Exhaust\App::usesSession($app->request))`. Remove workarounds that forced `Accept: application/json`.
- [ ] In `config/eloquent.php` pass `port` and, if you want it, `timezone` (see `stubs/config/eloquent.php`). With `timezone` set, MySQL `TIMESTAMP` and PostgreSQL `timestamptz` values are read and written in that zone: leave it unset if existing data assumes the server's.
- [ ] A custom error renderer or client that compares whole error bodies: `error_code` appears when an exception sets one.
- [ ] Log parsers: stack traces have no argument values and database errors show `?` instead of the bound values.

## 1.4.0 → 1.4.1

- [ ] `composer update seba1rx/exhaust phpmailer/phpmailer`: PHPMailer 7.4.1 is installed (6.x has open security advisories and no fix).
- [ ] Code that reads `getReplyToAddresses()` of the PHPMailer object: in 7.x it is a list of `[address, name]` pairs, not a map keyed by address.

## 1.3.3 → 1.4.0

- [ ] `composer update seba1rx/exhaust` and republish the assets (`engeen.js` and the drivers) into `public/`.
- [ ] Dialogs with a `timer` callback: the callback now also runs when the dialog is closed early (Escape, a button without callback, closed by code). If an action must run only when the time is up, give the buttons their own callbacks. A dialog with a timer and no buttons has no Ok button any more.
- [ ] Remove workarounds for the `echo` command in your shell (for example a custom `renderDocument`): `engeen.js` handles it now. Code that relied on `typeof Engeen` being undefined on `window` (`const`) sees a `window.Engeen` now.
- [ ] Optional: replace a `RequireCredentialVersion` wrapper class with the `credentials:Class::staticMethod` spec, and use `throughApp()` in tests that need the SPA flow, CSRF or response headers.
- [ ] Optional: add `sessionName`, `rotationChance`, `rotationGraceSeconds`, `replacedIdTtl` and `keys` (all `null`) to the `session` section of `config/config.php` and pass them in your `bootstrap.php`, as the reference one does.
- [ ] A negative `sessionLifetime` throws now.

## 1.3.2 → 1.3.3

- [ ] `composer update seba1rx/exhaust seba1rx/sessionadmin` (sessionadmin ^3.0.5 is required).
- [ ] Behind a load balancer that terminates TLS: list it in `request.trusted_proxies` and pass the session options in your `bootstrap.php`, as the reference one does: `new ExhaustSessionAdmin(['sessionLifetime' => ..., 'secure' => $app->conf->session->secure ?? null, 'sameSite' => $app->conf->session->sameSite ?? null, 'trustedProxies' => ...])`. Add `'secure' => null, 'sameSite' => null` to the `session` section of `config/config.php`. Apps that need the cookie cross-site set `'sameSite' => 'None'` (sent only with `Secure`).
- [ ] Code that read `app()->conf` through `json_encode(app())` or a dump: use `conf()`.
- [ ] Monitoring that parses the `message` of a failing `/ready` check: an exception now reads `check failed`; the detail is in the log (`Readiness check failed`). A skipped check has `"skipped": true` and `"ok": true`.
- [ ] Code that relied on `CastingTool::castToDetectedType()` returning floats for integer strings, or `''` for `null`.
- [ ] Code that compares the output of `MinifyTool`, `Commands::script()` or a minified page byte for byte: line breaks are kept now.
- [ ] Maintenance/construction curtains written as templates (Twig syntax) must become plain HTML or PHP files (`$status`, `$message`, `$retryAfter` are in scope). With Twig they never rendered. A curtain that starts with `<?xml` fails with `short_open_tag=On`: print that line with `<?= '<?xml ...?>' ?>`.
- [ ] Remove workarounds for the toast that disappeared (for example `setTimeout(() => Engeen.popToast...)` in a `script` command); use `Commands::toast()`. Republish the assets (`engeen.js` and drivers) into `public/`.
- [ ] Check that `sessionLifetime` and the other `ExhaustSessionAdmin` options have the right type: a wrong one throws now.

## 1.3.1 → 1.3.2

- [ ] `ZipTool::fileToZip()`: zips are now written to `storage/temp/`, not to `public/temp/`. Code that served the zip by its public URL must send it from a controller instead (e.g. a `->raw()` route). Delete the old `public/temp/` zips.
- [ ] `TextFileTool` with a relative `directory`: files now go under the app root (`storage/temp/` by default), not under the web root or the working directory. Look for files your code reads back from `public/storage/...`.
- [ ] Remove any use of `Exhaust\Mailer\ExhaustMailer`; build the message with `MailerWrapper` (`setCredentials()` instead of `setSenderCredetials()`).

## 1.2 → 1.3

### Tenancy (writes that used to run now throw)

- [ ] Search for `upsert(`, `insertUsing(`, `insertOrIgnoreUsing(` and `truncate(` on tenant models: they are refused. Use `updateOrCreate()`, or wrap maintenance code in `Tenant::withoutIsolation(fn () => ..., 'reason')`.
- [ ] Search for writes through `allTenants()`, `withoutGlobalScopes()`, `withoutGlobalScope(TenantScope::class)`, `toBase()` and `getQuery()`: a bulk update/delete needs the tenant condition (the model's scope gives it), and no top-level `orWhere()`/`whereNot()`. Cross-tenant jobs (provisioning, migrations of data, admin tools) go inside `Tenant::withoutIsolation()`.
- [ ] `Model::insert([...])` with an explicit tenant column must use the current tenant; rows without it get it filled.
- [ ] Code that changes the tenant of a row, or writes another company's row through a loaded instance, now throws. Seeders and fixtures that create rows for several tenants: `Tenant::run($id, fn () => ...)` per tenant, or `withoutIsolation()`.
- [ ] `attach`/`sync`/`detach` on a `belongsToMany`/`morphToMany` of a tenant model need an owning model of the current tenant. The related ids are not checked: validate ids that come from the payload.
- [ ] Code that calls `Tenant::run()` inside `withoutIsolation()` and expected the bypass to go on inside it: `run()` is isolated now.
- [ ] Optional: child tables without the tenant column can drop app-level guards in favour of `ScopedViaParent`, and migrations can add `TenantSchema::foreignKey()` after `crossTenantRows()` returns 0.

### Errors and logs

- [ ] Log parsers, alerts and dashboards that match the fully qualified exception class in the `error_log` line: it is the short class now, and database errors read `QueryException [SQLSTATE]: message` with values masked.
- [ ] If the app wraps `reportUsing()` or keeps a `set_exception_handler()` / `set_error_handler()` for Sentry or logs, move it to `ErrorResponder::addReporter()` and `ErrorResponder::convertPhpErrors()`. `reportUsing()` is deprecated and turns off the `error_log` default.
- [ ] Scripts that parse the output of a failing `bin/engeen` command: it prints one safe line and exits with 1; add `-v` for the full error.

### Requests and commands

- [ ] Clients that POST a JSON list (`[...]`) and controllers that read it from the payload as `$payload[0]`: read `app()->request->json()`.
- [ ] Legacy middlewares that set `terminate_session`: the commands they queued are now sent. Check that they queue what the user should see (a dialog, a redirect).
- [ ] Code that caught the exception of `Commands::html($id, '')`: it now empties the element (`Commands::clear($id)` says it better).
- [ ] Read passwords and codes with `Request::rawString()` / `input()`, not from the cast payload (`"007"`, `"TRUE"`).
- [ ] Behind a load balancer or proxy, set `request.trusted_proxies` (CIDRs): `RateLimit` and `clientIp()` then use the real client. Without it nothing changes for IPv4; IPv6 clients now share a limit per /64.

### Stubs and front end

- [ ] Copy the new `resources/js/engeen.js` to `public/`. To turn on CSRF: add `<?= Exhaust\Security\Csrf::metaTag() ?>` (or the template equivalent) to the shell, then `"request" => ["csrf" => true]` (or the `csrf` middleware on the routes). API clients keep working: `api`/`raw` routes are not checked by `request.csrf`.
- [ ] Copy the new keys of `stubs/config/config.php`: `request.csrf`, `request.trusted_proxies`.
- [ ] `stubs/config/eloquent.php` registers an event dispatcher: once copied, model events and observers that never fired start firing. Review them before copying.
- [ ] `make:*` now writes into the directory of the `App\` namespace of composer.json (`App/` in the skeleton). Move files that 1.2 created in `app/` if the app's namespace points to `App/`.

## 1.1 → 1.2

### Routes

- [ ] Add `php bin/engeen route:check` to CI. Without `debug.backend` the app no longer checks for ambiguous routes on every request (set `"routing" => ["check_ambiguity" => true]` to keep the runtime check).
- [ ] Add `php bin/engeen route:cache` to the deploy, then restart PHP-FPM/Apache or reset opcache when `opcache.validate_timestamps=0`. The cache is ignored as soon as `config/routes.php` or a file it includes changes, so a forgotten `route:clear` never serves stale routes.
- [ ] Move side effects out of `config/routes.php` (`Pipeline::alias(...)`, constants, helpers) into `bootstrap.php`: with a fresh route cache `routes.php` does not run. `route:cache` warns when `routes.php` registers aliases.
- [ ] Middlewares given as instances (`new HmacSignature('secret')`) or closures can not be cached: `route:cache` fails and names the route, key and index. Use string specs (`HmacSignature::class . ':secret'`, aliases like `'throttle:60,60'`) on routes you want cached, or skip `route:cache`.
- [ ] Routes that 1.1 rejected because of a literal next to a param (`/users/me` + `/users/{id}`) are now accepted; the route with more literals wins, whatever the declaration order. Nothing that 1.1 accepted is rejected.
- [ ] Code that catches the ambiguity error by message: it is now `Exhaust\Routing\AmbiguousRoutesException` (still an `\Exception`), with `pairs()`.

### Commands and engeen.js

- [ ] `Commands::script()` now accumulates. If a controller relied on the last call overwriting the previous ones, pass `replace: true`.
- [ ] Copy the new `resources/js/engeen.js` to `public/` (it runs the commands of 4xx/5xx answers and calls `Engeen.request.onError()` for network errors and answers without commands). Override `Engeen.request.onError = (status, data) => { ... }` if you want another behaviour.
- [ ] `Commands::includeScript()` / `includeCss()` work now; they never did before. If the app worked around them by injecting `<script>` tags from `Commands::script()`, it can switch back. `Engeen.executeCommands()` now returns a Promise: code that calls it directly and needs the commands to have run must `await` it.
- [ ] jQuery (or other) clients of SPA routes: 4xx/5xx answers now run `.fail()` instead of `.done()`. Use `.always()` or `.fail(xhr => run(xhr.responseJSON))`.

### Statuses (see the table in the README, "HTTP errors and status codes")

- [ ] `App\Controllers\NotFound` answers **404** now. To keep 200, return `Response::json(Commands::all(), 200)` from it. Set `"routing" => ["not_found_controller" => null]` to use the built-in 404 dialog, or another class.
- [ ] Paths in `request.ignore` that reach PHP answer 404 (the web server should serve them). Entries are matched by whole leading segments (`'assets'`, `'/assets'`, `'assets/vendor'`).
- [ ] Remote addresses not allowed answer 403 `Forbidden` (was 500 with the address in the message). The address is logged with `Log::warning('Remote address not allowed', ['ip' => ..., 'request_id' => ...])`.
- [ ] Invalid UTF-8 in commands or error bodies is replaced with U+FFFD and the answer is shown (it used to be an empty 200). Look for mojibake (`�`) in screens fed by latin1 data.
- [ ] `enMantencion()` / `enConstruccion()` answer **503 + Retry-After** (set `"maintenance" => ["retry_after" => 600]`, or pass the seconds). Monitors that expected 200 during maintenance must accept 503.
- [ ] Error pages: `500.html` keeps answering every status, as in 1.1, and keeps its variables (`$t`, `$conf`, `$request`, `$debug`). Add `resources/html_curtains/404.html` or `4xx.html` (or branch on `$status`) so a 404/422 in the browser does not look like a server error. New curtains also get `$status`, `$message` and `$requestId`.
- [ ] `exception.show_detail` is `false` in the new config stub: keep it `true` only in development (it shows internal messages in the SPA dialog and the curtains).
- [ ] Error dialog texts can be set with `"exception" => ["dialog" => ["title" => "{reason}", "text" => null]]`.
- [ ] Errors handled by `App::run()` no longer reach `set_exception_handler()`. If the app reports errors there (Sentry, logs), register it with `ErrorResponder::addReporter(fn (\Throwable $e, Request $r, array $context) => ...)` in bootstrap (1.3; `reportUsing()` still works but replaces every reporter, including the `error_log` default).
- [ ] Clients that parse the SPA error body: `log.error` is `{text}` and `log.debug` is `{text, details}`.

### Session

- [ ] Mark routes that only read the session (dashboards, lists, polling) with `->readOnlySession()` or a `'session' => 'readonly'` group, so parallel requests of one user stop waiting for each other. Keep `session.default_mode` on `'write'` unless every route is audited.
- [ ] The session is released before the route middlewares: a middleware that writes the session (rotating CSRF token, switching company) must use `app()->sessionManager->write()`, or its routes must stay `write`.
- [ ] Check `session.use_strict_mode=1` in php.ini (production recommendation).
- [ ] 1.2.1, with `seba1rx/sessionadmin` 3.0.2: empty the session store on deploy (sessions already authenticated are not invalidated), and check every `createUserSession()` call, which can now throw `SessionAdminException`.
- [ ] In those routes, writes to `$_SESSION` are discarded: wrap them in `app()->sessionManager->write(fn () => ...)`, or mark the route `readOnlySession(false)`. In debug, a discarded write is logged as a warning. Login and logout reopen the session by themselves.

### Payload, console, paths

- [ ] If the app still depends on the 1.0 cast of JSON `null` to `''`, turn on `"request" => ["legacy_null_as_empty_string" => true]` temporarily and fix the reads (`(string) ($payload['note'] ?? '')`). The flag goes away in 2.0.
- [ ] Apps that manage the schema with another tool: `'disable' => ['migrate', 'migrate:*', 'make:migration', 'db:seed']` in `config/console.php`. A command of the app with a built-in name replaces the built-in one.
- [ ] Define `APP_ROOT` in `public/index.php` (`define('APP_ROOT', dirname(__DIR__));`) and copy the new `stubs/bin/engeen`, which defines it for the CLI, and copy the new `config/constants.php` and `config/templating/*.php` stubs: they build paths with `Exhaust\Support\Paths::base()`.
- [ ] Tests using `InteractsWithHttp` keep getting JSON errors (text on raw routes) as in 1.1. Set `protected bool $negotiateErrorFormat = true;` to assert on the production formats (commands, curtains).
- [ ] Copy the new keys of `stubs/config/config.php` (`routing`, `session.default_mode`, `request.legacy_null_as_empty_string`, `exception.dialog`, `maintenance`) and `stubs/config/console.php` (`disable`).

## 1.0 → 1.1

- [ ] **Payload casting**: `"FALSE"` is `false`, `"007"` and huge integers stay strings, `"42"` is `int`, JSON `null` stays `null` (was `''`), booleans stay booleans (were `"1"`/`""`), nested arrays keep their structure. Review the code that compared with `''` or `'1'`.
- [ ] **Controller signature**: path params come first, then the payload: `show($id, array $payload)`.
- [ ] **Unknown paths**: POST or JSON clients on an unknown path get 404 instead of the main template; a known path with another method gets 405. `App\Controllers\NotFound` is optional.
- [ ] **New routes** `/health` and `/ready` (disable with `"health" => ["enabled" => false]`, or define those paths in the app).
- [ ] **`Router::direct()`** may return a `Response`; code that called it directly must handle that.
- [ ] **Stubs**: copy `bin/engeen`, `config/console.php` and the updated `config/config.php` / templating stubs.
