# Upgrade guide

Checklists for apps that consume `seba1rx/exhaust`. Details of each change are in [CHANGELOG.md](CHANGELOG.md).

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
