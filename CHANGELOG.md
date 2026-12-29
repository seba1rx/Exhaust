# Changelog

## 1.10.0 (2026-12-29)

### Added

- **`app()->onTerminate(callable)`**: hooks that run after `run()` sent the response, once and in order (a failing hook is reported and the rest still run). With at least one hook, `run()` first closes the session and, under PHP-FPM or LiteSpeed, the connection, so the client already has its answer. Meant for work that must not delay the user and must follow the commit, such as flushing the publication queue of `seba1rx/exhaust-websocket`. `app()->terminate($response)` runs them after `handle()` without `run()`. A transaction the request left open is rolled back (and logged) before the hooks, and a hook may register another one.
- `Engeen.tabHeaders()`.

### Changed — check when upgrading

- **`engeen.js` sends `X-TabManager-TabId`** on every same-origin request when `seba1rx/tabmanager`'s client is on the page and has a valid tab id. Before, SPA requests carried no tab id and tabmanager fell back to its cookie, which all the tabs of a browser share, so per-tab session data could mix between tabs. Apps without tabmanager see no change. A proxy or firewall that filters request headers must let it through. Requests to another origin never carry it.
- Apps that register `onTerminate()` hooks: after `run()`, the session is closed and (PHP-FPM) the client is gone. Code in `public/index.php` after `app()->run()` can no longer write to `$_SESSION` or print to the client in those apps. Without hooks nothing changes.

## 1.9.1 (2026-12-27)

### Fixed

- **`engeen.js`: a request without `showLoading` could close a dialog opened by a different, concurrent request.** `executeCommands()` always closed the dialog driver's current popup when its own response carried none — including the real dialog a *different*, still-pending request had just shown, since the driver shows one popup at a time and both requests shared that state. In practice: navigating to an unmatched route shows the "page not found" dialog, but an unrelated background request finishing around the same time (a polling `GET` with no `showLoading`) closed it within milliseconds, before it could be read. `executeCommands()` now closes the dialog only when told to by the request that itself opened it.

### Changed — check when upgrading

- `Engeen.executeCommands(response, allowed)` gained a third parameter, `closeOwnLoadingDialog` (default `false`). `Engeen.request.send()` already passes it correctly. Code that calls `executeCommands()` directly (not through `Engeen.request.send`/`.get`/`.post`/etc.) and relies on it closing a loading dialog it opened itself must now pass `true` explicitly.

## 1.9.0 (2026-12-17)

### Fixed

- **Queue worker: a transaction a job left open swallowed what came after it.** The retry, the failed job and the writes of the following jobs ran inside it and were never committed. The worker now rolls it back (opened with the query builder or with plain SQL) before writing anything and before `failed()`.

### Added

- **`Tenant::resync()`**: tells the `onChange()` listeners the current tenant again. The worker calls it after rolling back a job's transaction or renewing the session, because PostgreSQL reverts `set_config()` on rollback.
- **`queue:work --fresh-connection`** (`WorkerOptions(freshConnection: true)`): the database connections are renewed after each job, so session settings (`SET`, `set_config`, temporary tables, advisory locks) do not reach the next one. Off by default.

### Changed — check when upgrading

- A job that returns with a transaction still open now fails (and is retried): its writes are rolled back instead of being reported as processed.

## 1.8.0 (2026-12-10)

### Security

- **`ScopedViaParent` with a text parent key let one tenant write under another tenant's parent** (since 1.3.0). A key of digits was turned into an integer to look the parent up, but stored as sent: with an own parent `'7'` and a foreign `'007'`, inserting `'007'` passed the check (MySQL compares a text column with a number numerically) and the row ended up in the other tenant, and an own row could be moved there. Text keys are now compared exactly as they are stored. Apps whose parents have integer keys were not affected.

### Changed — check when upgrading

- A parent with an integer primary key only accepts integers and digit strings. `"5abc"` or `"5e2"` are now refused with a `RuntimeException`; before, MySQL rejected them in strict mode and converted them otherwise.
- A parent model with a text primary key must declare `protected $keyType = 'string';` (Eloquent's default is `int`), or its keys are refused.

### Added

- **`LoginThrottle(maxPerIdentifier: …)`**: a limit per identifier across every IP, for attacks spread over many addresses (without it, 500 addresses could try 2500 passwords on one user). Off by default.
- **`LoginThrottle::clearIdentifier($identifier)`**: unblocks a user from every IP.
- **`Exhaust\Cache\DatabaseCache`**: a cache in an SQL table, to share login limits and the rest of the cache between hosts. Tested on MySQL.
- **`request.text_fields`**: fields whose strings the payload never casts, at any depth (exact names or prefixes ending in `*`). Until now a nested value such as `items[0].code = "1.10"` arrived as `1.1`; `rawString()` only reaches top-level fields. Empty by default: nothing changes unless you declare fields.

## 1.7.0 (2026-12-09)

### Security

- **`assignValue` ran the value as JavaScript.** `engeen.js` built the assignment with `eval`, so a text with a quote (`a'; …; //`) executed code in the page of anyone who received it. Any app that passed user text to `Commands::assignValue()` was affected. The client now assigns the value as data. The name must be plain identifiers separated by dots; `__proto__`, `constructor` and `prototype` are refused.

### Added

- **`Engeen.executeCommands(response, allowed)`**: an optional list of the commands that may run; the others are ignored with a warning. For push channels such as websockets, to leave out `script`, `echo`, `assignValue` and `includeScript`. `Engeen.commandNames` lists every command. (Corrected after the release: the list filters names only. `html` and `toast` render HTML, so a publisher that controls their content can still run code.)

### Fixed

- `Commands::assignValue()` kept only the last call and the client applied only the first entry. Every call now adds one assignment and the client applies them all.

### Changed — check when upgrading

- A name given to `assignValue` that is not a dotted identifier (`items[0]`, `a-b`, an expression) is now refused by the client with a console error. Before it was evaluated as JavaScript.
- Removed the empty `src/Websocket/` folder; the websocket code lives in its own package.
- Requires `seba1rx/sessionadmin` ^3.1.0, which fixes the IP check for IPv4 clients reported as IPv6 (`::ffff:a.b.c.d`). Sessions opened from some IPv6 addresses end once after the update.
## 1.6.1 (2026-12-08)

### Fixed

- Under Apache (mod_php), reopening a released session (`write()` on a `readOnlySession()` route) sent the session cookie twice. Needs `seba1rx/sessionadmin` 3.0.6, which also stops sending replaced ids on login and logout.

## 1.6.0 (2026-12-08)

### Security

- **Child tables (`ScopedViaParent`): a bulk update or delete could reach another tenant's rows** if its conditions used `orWhereNot()` or an OR inside `whereRaw()`. The caller's conditions are now always grouped. (1.1.0 to 1.5.2.)
- A custom pivot model (`using()`) could write a row for another owner through the extra attributes of `attach`/`updateExistingPivot`; it now throws.

### Added

- **`Tenant::resolveUsing()`**: a source for the tenant, e.g. the logged-in user, asked while `set()`/`run()` did not decide one.
- **`Tenant::table($table, $connection, $column)`**: a query builder filtered by the tenant, for code without a model, with the same write guards.

### Fixed

- **`belongsToMany` from a tenant model to another tenant model** put the tenant column in the pivot insert, and `detach` threw. **To a child model** (`ScopedViaParent`), `attach` and `detach` threw. Pivot statements now go to the pivot table, only on the owning model's rows, with the tenant column only if the pivot has it.

### Changed — check when upgrading

- `newPivotStatement()` of a tenant model's `belongsToMany`/`morphToMany` now requires an owning model of the current tenant.
- A resolver that throws is ignored by log lines; everywhere else the exception comes out.

## 1.5.2 (2026-12-08)

### Fixed

- The console did not show the advice for MySQL error 1419 (added in 1.5.0) unless run with `-v`.

## 1.5.1 (2026-12-08)

### Security

- **Routes without `->name()` are throttled and deduplicated again.** Their name was random on every request, and `RateLimit` (`throttle`) and `Idempotent`/`IdempotentReplay` scope their keys by it: `throttle` never limited those routes and a repeated idempotency key ran the operation again. The default name now comes from the method and path. (Cached routes kept the name of the moment of `route:cache`.)

### Fixed

- New `App::answersWithCommands($request)`: whether the controller's array is sent as SPA commands.
- A route without `->api()` under `request.api_prefixes` now goes straight to its controller, like an api route: a browser navigation answered 500 (the SPA shell needs a session), and an async request got its array as SPA commands (now it is plain JSON: `[]` stays `[]`).

### Changed — check when upgrading

- `throttle` on routes without a name starts answering 429: check that the limits are the ones you want.

## 1.5.0 (2026-12-08)

API paths without a session, idempotency that replays the first response, and secrets kept out of logs.

### Security

- **Idempotency keys carry the current tenant.** Two companies that sent the same `Idempotency-Key` to a route shared it: the second one was answered as a duplicate and its operation did not run.
- **Logged traces have no argument values** (`Exceptions\Trace`): a token or password passed to a function could reach the log with `exception.show_trace`.
- **Database errors are logged without the bound values** by `JsonLogger`, the queue worker, `failed_jobs.exception` and `/ready` (`SafeMessage::message()`).
- **`Redactor::redactBody()` masks XML bodies** (SOAP tokens went to the HTTP client log as they were).
- **The worker restores the log context after each job** and tags its lines with the job's tenant: what one job added was written on the next company's lines.
- `X-Request-Id` is no longer accepted with a trailing line break.

### Added

- **`request.api_prefixes`** (e.g. `['/api/']`): no PHP session under those paths, and their errors, 404 and 405 included, are JSON for any client. New `Request::pathSegments()` (the router's own splitting), `Request::isApiPath()` and `App::usesSession()`.
- **`IdempotentReplay` middleware** (`idempotent-replay:Idempotency-Key`): a retry gets the response of the first attempt (`Idempotent-Replayed: true`), 409 while it runs, 422 when the key comes with another request. New `Contracts\ReplayableIdempotencyBlueprint`, implemented by both stores, and `Idempotency::scope()`.
- **Machine error codes:** `HttpException::withErrorCode()` and `Response::error(errorCode:)` add `error_code` to JSON and Commands answers.
- **`Tenant::onChange(fn ($new, $previous) => ...)`**, e.g. to give the database session the tenant for row level security.
- **`HttpClient::retryWhen()`** decides each retry with the response or the error, and **`ConnectionException::requestMayHaveBeenSent()`** tells a refused connection from a lost response.
- **`RateLimit` budgets:** a name as third argument (`throttle:60,60,burst`) counts apart from other limiters.
- **`AuditLog::immutable(['admin.'])`** and `AuditLog::reset()`.
- **`Command::secret($question)`** reads a password without echo.
- **`Support\Process::run()`**: an external program without a shell, with time and output limits, stdin and extra file descriptors.
- **`DatabaseHandler::dsn()` / `timezoneStatement()`** and a `timezone` option of the database connection.
- `LogContext::fields()` and `replace()`.
- The dialog of an expired page (419) has a **Reload** button.

### Fixed

- `DatabaseHandler` could not connect to PostgreSQL: the DSN always carried `charset=utf8mb4`. The configured `charset` is now used, for MySQL and MariaDB only. Its class name is now spelled like its file (`DatabaseHandler`), so naming it first as in the file name or the class name works.
- The `config/eloquent.php` stub did not pass `port`.
- `AmbiguityDetector::segments()` had a return type that static analysers read as a list of arrays.

### Changed — check when upgrading

- `DatabaseHandler` connects with the configured `charset` (it was always `utf8mb4`): a `utf8` in the config now means utf8mb3.
- With a tenant set, the keys of `Idempotent` change: keys claimed before the upgrade are not recognised.
- `route:check` also fails when a route middleware can not be built (unknown alias, wrong arguments); `route:cache` warns.
- `DatabaseIdempotencyStore` needs a `record` column for `IdempotentReplay`: `createTable()` adds it to an existing table.
- `Redactor::redactBody()` changes bodies that start with `<`.
- A failing migration with MySQL error 1419 throws a `RuntimeException` that explains the fix (the original is `getPrevious()`).

## 1.4.1 (2026-12-06)

Security maintenance: the mailer dependency can move to the fixed PHPMailer 7.4.

### Changed — check when upgrading

- **`phpmailer/phpmailer` is now `^6.12 || ^7.4`** (it was `^6.0`). Every 6.x release is affected by the advisories published on 2026-12-04 (header injection through `Priority`, `type` and the DKIM properties, STARTTLS buffer, IDN address injection, attachment name escaping, `html2text()` ReDoS); the fixes ship only in 7.4.0, and Composer refused to install the package with 6.x. Run `composer update seba1rx/exhaust phpmailer/phpmailer`. `MailerWrapper` is unchanged.
- In PHPMailer 7.x `getReplyToAddresses()` returns a list of `[address, name]` pairs, not a map keyed by address. Code that reads `$mailer->mailerObject->getReplyToAddresses()` directly must handle both shapes.
## 1.4.0 (2026-12-03)

Tests that go through the whole app, the `echo` command in `engeen.js`, dialogs with a timer that close by themselves, and more session options.

### Added

- **`InteractsWithHttp::throughApp()`** sends a test request through `App::handle()`, as a web server request runs. `http()` calls the router directly, so the SPA flow (a navigation to an `spa` route renders the main template), `request.csrf`, `readOnlySession()`, `noStore()`, `Commands::header()`, the `onResponse()` hooks and the production error format never ran there, and a test could pass while production answered something else. `throughApp()` needs a booted app.
- **`TestResponse::header($name)`** (null when missing) and **`assertHeaderContains($name, $text)`**, for values such as `text/html; charset=utf-8`.
- **`RequireCredentialVersion` takes a `'Class::staticMethod'` string or an invocable class name** besides a closure, and the new **`credentials` alias** uses it in route specs, which the route cache accepts: `->middleware('credentials:App\Models\User::currentCredentialVersion')`. A string that is not usable throws `InvalidArgumentException` when the middleware is built.
- **More `ExhaustSessionAdmin` options** (the class is final, so they come in `$conf`): `sessionName`, `rotationChance`, `rotationGraceSeconds`, `replacedIdTtl` and `keys`. The reference `bootstrap.php` reads them from the `session` section of the configuration; `null` keeps the sessionadmin default.
- **`engeen.js` handles the `echo` command** (`Commands::echo()`): the document replaces the page (metas, title and stylesheets in the head, then the body) and its scripts run in order, without loading again those already on the page. The other commands of the response apply to the new page. A `fetch` answered with `echo` used to end in `onError` ("Unexpected response"). New `Engeen.renderDocument(html)`.
- Unit tests of `engeen.js` and the dialog drivers in `tests/js` (`node --test tests/js`), run by PHPUnit when Node.js is installed.

### Changed — check when upgrading

- **SweetAlert2 driver, dialogs with a timer.** A dialog with a timer and no buttons no longer shows an Ok button (it closes by itself). The timer callback is now the dialog's default action: it runs whenever the dialog closes without a button callback (timer end, Escape, a button without callback, closed by code); before, it ran only when the timer ended, so closing the dialog early skipped it.
- **`engeen.js` and the drivers can run more than once in a page.** They are declared as `var Engeen = globalThis.Engeen ?? {...}` (also `EngeenSwal2Driver` and `EngeenNotiflixDriver`) instead of `const`: running the script again (a document rendered by `echo` that includes it) keeps the first object and its registered driver, instead of throwing "Identifier has already been declared". They are now properties of `window`.
- **`ExhaustSessionAdmin` refuses a negative `sessionLifetime`** (it was accepted). The new options are checked too: a wrong value throws `InvalidArgumentException`.
- **The `credentials` middleware alias is built in.** An app that registered its own `credentials` alias keeps it (its `Pipeline::alias()` call replaces the built-in one), but `Pipeline::resetAliases()` brings back the built-in one.

### Documentation

- README and `llms.txt`: a navigation to an `spa` route never reaches the controller (nor its middlewares), with a shell example; what `http()` and `throughApp()` cover.
- `llms.txt` listed the dialog timer callbacks as rejected by `validateCommands()`; that was fixed in 1.3.0.

## 1.3.3 (2026-12-03)

Maintenance pages with Twig, safe minification, no database connection on every request, and the session cookie behind a TLS proxy. Requires `seba1rx/sessionadmin` ^3.0.5.

### Security

- **`json_encode(app())`, `var_dump(app())` and `print_r(app())` printed the configuration**, with the database and mail passwords. `App` now implements `JsonSerializable` (only `appid`) and `__debugInfo()` (`conf` and `dbLink` show `[hidden]`). Read the configuration with `conf()`.
- **`/ready` answered the text of a failing check's exception**, which for a database error includes host, port, database name and SQL, on a public endpoint. It now answers `"message": "check failed"` and logs the exception (`Readiness check failed`, with `check` and `error`) through `Log`. The storage check no longer shows the directory path. Strings returned by a check are still shown as they are.
- **Session cookie behind a proxy that terminates TLS** (with sessionadmin 3.0.5): `ExhaustSessionAdmin` takes `secure`, `sameSite` and `trustedProxies` in its `$conf`. The reference `bootstrap.php` passes `session.secure`, `session.sameSite` and `request.trusted_proxies` (the same proxies `ClientIp` believes), so the cookie gets `Secure` when the load balancer sends `X-Forwarded-Proto: https`. The cookie always carries `SameSite` (default `Lax`).

### Changed — check when upgrading

- **`MinifyTool` rewritten.** `js()` read `//` as a comment anywhere, so `'https://…'` in a string cut the script, and it joined lines, which broke code without semicolons. JavaScript is now read token by token: strings, template literals and regular expressions are never changed, comments are removed, spaces collapse and **line breaks are kept**. `html()` keeps the white space of `<pre>` and `<textarea>` (it collapsed it), no longer loses the code after a `//` comment in a `<script>`, leaves scripts that are not JavaScript (`type="application/json"`, `module`, templates) in place, and puts the joined inline script before `</body>` (it went after `</html>`). Output of `Commands::script()` and of minified pages now has line breaks.
- **`CastingTool::castToDetectedType()` follows the request payload rules** (`Request` now uses it): `'42'` → `42` (was `42.0`), `'007'`, `'1e3'` and ids longer than 18 digits stay strings (were `7.0`, `1000.0`, `1.0E+20`), `null` stays `null` (was `''`), and arrays are cast recursively (were `'Array'`).
- **`ExhaustSessionAdmin` checks the types of its options** and throws `InvalidArgumentException` for a wrong one (`sessionLifetime` that is not a number of seconds, `secure` that is not a bool, ...). A numeric string lifetime (from an environment variable) is accepted.
- **Maintenance and construction curtains are PHP files run without the template engine**, like the error curtains: `$status` (503), `$message`, `$retryAfter`, `$request` and `$conf` are in scope. Looked up in `CURTAINS` when the app defines it, then `resources/html_curtains/`; without one the page is `<h1>503 Service Unavailable</h1>`. Plain HTML curtains work unchanged.
- **`clog()` writes non-strings as JSON** (`false` and `null` are visible; `null` was a deprecation notice). Its docblock says where it writes: PHP's error log, not the browser console.

### Fixed

- **`maintenanceResponse()`, `constructionResponse()`, `enMantencion()` and `enConstruccion()` answered 500 with Twig**: the curtain was rendered through the template engine with an absolute path, which Twig refuses.
- **`App::init()` connected to the database on every request**, even when no route used it: without a database every request logged `PDO E ... Connection refused`, and an unreachable host made every request wait for the connection timeout. `$dbLink` is now a lazy proxy (new `App::databaseLink()`) that connects on first use.
- **`/ready` reported `database: ok` without a database.** A check can now return `Health::skipped('reason')`: it passes, and `/ready` shows `"skipped": true` and the reason. The default database check is skipped when Eloquent is not configured, and the storage check when there is no storage directory.
- **`migrate` (and the other migration commands) without a database configured** failed with `Call to a member function getConnection() on null`. `MigrationRunner` now throws a `LogicException` that says a database connection is needed.
- **`Commands::toast()` did not exist**, although the README documented it (`Error: Call to undefined method`). Added: `Commands::toast('success', ['title' => 'Saved', 'duration' => 3000, 'position' => 'top-end'])`.
- **A toast shown while handling a response disappeared at once with the SweetAlert2 driver**: `engeen.js` closes the loading dialog after running the commands, and SweetAlert2 shows one popup at a time, so the toast was the popup it closed. The driver's `close()` now leaves a toast alone. This covers `Commands::toast()` and `Engeen.popToast` called from a `script` command.
- **The reference `bootstrap.php` printed two lines on every CLI run**, which polluted the output of commands that is parsed. They are printed only with `-v`/`--verbose` or `EXHAUST_VERBOSE=1`.
- Template paths with a leading slash produced `…//resources/engeen_templates` in the loaders (and in error messages): the leading slash of `pathToTemplates`, `pathToFrameworkTemplates`, `pathToCompilation` and `pathToCache` is removed for every engine (it was only for two of them with Twig).
- The default loading text of `engeen.js` and both drivers is English (`Processing request`). The SweetAlert2 driver documents that it needs SweetAlert2 11.15 or later (it uses `draggable`).

## 1.3.2 (2026-12-03)

Fixes the tools that never worked (`DomTool`, `ZipTool`, `TextFileTool`, `MailerWrapper`).

### Changed — check when upgrading

- **`ZipTool::fileToZip()` writes to `storage/temp/` of the app** (`Paths::storage('temp')`), not to `DOCUMENT_ROOT/temp/`, where the zip could be downloaded by anyone. New optional third argument `$directory`. Only the base name of `$outputName` is used (no `../`).
- **`TextFileTool` resolves a relative directory from the app root** (`Paths::base()`). Before, it created the directory under `DOCUMENT_ROOT` (public in a web request) but opened the file relative to the working directory. The default directory is still `storage/temp`; an absolute directory is used as is. Only the base name of the file name is used (no `../`).
- **`Exhaust\Mailer\ExhaustMailer` removed** (file `src/Mailer/EngineMailer.php`). It could not be autoloaded under its name, had a placeholder SMTP server and called a method that does not exist.

### Fixed

- **`DomTool`:** every method threw "Access to undeclared static property". Each method now parses its input and returns the resulting HTML: a fragment for a fragment, the whole document for a document. `setAttribute()` takes an optional `$selector` (default: the top-level elements). New `DomTool::getHtml()` and `DomTool::clear()`.
- **`ZipTool::fileToZip()`** always returned `false` (a `return` in `finally`), and an unreadable file escaped as an exception. It returns the path, or `false` with a log line.
- **`TextFileTool`:** `writeContentToFile()` before `createFile()` failed with a `TypeError`; it returns `false`. `createFile()` returns `false` when the directory can not be created. `getFullPathToFile()` is the file that was opened.
- **`MailerWrapper`:** the constructor was named `__constructor`, so PHPMailer was never created and every method failed. Also fixed: `addRecipient()` passed the name as the address, and `setSubject()`, `setBody()`, `setAltBody()` called properties as methods. New `setCredentials()`; `setSenderCredetials()` still works (deprecated). `echoToCli()` prints a summary (server, sender, recipients, subject), never the credentials.

## 1.3.1 (2026-12-03)

### Fixed

- **The CSRF 419 reached clients as a 500 on Apache** (Vesubio #30). Apache + mod_php replaces a status it does not know, set only with `http_response_code()`, with `500 Internal Server Error`. `Response::send()` now sends an explicit status line (`HTTP/1.1 419 Page Expired`) for every status with a known reason phrase; other codes keep `http_response_code()`. The body (commands, dialog) was already right.
- **CSRF on login pages:** requires `seba1rx/sessionadmin` ^3.0.4. Older releases emptied the session of a visitor who is not logged in on every request, so the token printed for a login form never matched and every login answered 419.

## 1.3.0 (2026-12-02)

### Changed — check when upgrading

Every item below changes what an existing app sees. The checklist is in [UPGRADE.md](UPGRADE.md#12--13).

- **Tenancy writes are guarded** (Vesubio #9, #10, #11, #12): `BelongsToTenant` models now refuse, by throwing a `RuntimeException`, writes that 1.2 executed:
  - `Model::insert()`, `insertOrIgnore()`, `insertGetId()` with a row of another tenant (rows without the column still get the current one);
  - bulk update/delete without the tenant condition as a top-level AND, or with a top-level OR: `withoutGlobalScopes()->update()`, `allTenants()->delete()`, `getQuery()->orWhere(...)->delete()`;
  - any write of the tenant column through a bulk update;
  - `upsert()`, `insertUsing()`, `insertOrIgnoreUsing()` and `truncate()`, always (use `updateOrCreate()`, or `Tenant::withoutIsolation()` for maintenance);
  - update, delete or increment of an instance loaded with another tenant; and an instance forged with another tenant's id now affects 0 rows instead of writing it;
  - `attach`/`detach`/`sync`/`toggle`/`updateExistingPivot` of `belongsToMany`/`morphToMany` when the owning model does not resolve with its scope.
  `Tenant::run()` now runs its callback isolated even inside `Tenant::withoutIsolation()`.
- The default `error_log` line names the exception by its short class and masks database values (`QueryException [23000]: Duplicate entry '?' for key 'users.email'`); it no longer includes the SQL nor the bindings, and it ends with the `withContext()` data. Update log parsers that read the fully qualified class.
- `run()` logs one warning when the app set its own exception handler (which `run()` bypasses since 1.2): register it with `ErrorResponder::addReporter()`.
- Console commands that throw print the safe message and exit with 1, instead of Symfony's full error rendering; `-v` shows everything as before.
- A JSON body whose top level is a list (`[1,2]`) is no longer merged into the payload as `0`, `1`... keys (and no longer makes `Request::toObject()` fail with a 500): read it with `json()`.
- A legacy middleware that set `terminate_session` now sends the commands it had queued (dialog, redirect) instead of an empty answer.
- `Commands::html($nodeId, '')` empties the element; it used to throw. `validateCommands()` now rejects `html` values that are not strings.
- `make:*` writes into the directory of the app's `App\` namespace (from its composer.json: `App/` in the Engeen skeleton, it used to be `app/`), and `tenancy:audit` reads `<that dir>/Models`.
- `RateLimit` keys by `Request::clientIp()`: behind `request.trusted_proxies` that is the real client, and IPv6 clients share their /64.
- `engeen.js` sends `X-CSRF-Token` on non-GET requests when the page has `<meta name="csrf-token">`, and masks sensitive keys (password, token, ...) in its debug output.
- Stubs: `debug.frontend` and `debug.database` start off; `eloquent.php` registers an event dispatcher, so model events and observers start firing in apps that copy it.

### Added

- **Tenancy** (Vesubio #9–#12, E4b, E4c):
  - `ScopedViaParent` (`const TENANT_PARENT`) isolates child tables without the tenant column through their parent: reads `whereHas(parent)`, update/delete restricted to `fk IN (own parents)` inside the statement, inserts and FK changes checked; it chains (desk → area → branch).
  - `Tenant::withoutIsolation(fn, 'reason')` for deliberate cross-tenant work (mandatory reason), `Tenant::isolationSuspended()`, `Tenant::same()` (strict tenant comparison).
  - `TenantSchema::parentKey()`, `foreignKey()` and `crossTenantRows()`: composite foreign keys `(fk, tenant) → parent (id, tenant)` so the database refuses cross-tenant children.
  - `BelongsToTenant` works with `SoftDeletes`.
- `Commands::clear($nodeId)`.
- `Request::input($key)` and `Request::rawString($key)`: a field exactly as sent, without the payload casting (passwords, codes: `"007"`, `"1.50"`, `"TRUE"`).
- `Support\Paths::appDir()`: the directory of the app's `App\` namespace, read from its composer.json.
- **One error funnel** (Vesubio #28): `ErrorResponder::addReporter()` (reporters add up, after the `error_log` default), `dontReport()`, `withoutDefaultReporter()`, `withContext()`, public `report()`, `convertPhpErrors()` (warnings and notices become `ErrorException`, respecting `@`; deprecations logged once).
- `Exceptions\SafeMessage`: a database error as SQLSTATE plus driver message with values masked, without SQL nor bindings (Vesubio #14).
- Response headers from SPA controllers: `Commands::header($name, $value)` (rejects line breaks), and `->noStore()` / group `'no_store' => true` for `Cache-Control: no-store, private` on the route's answers, errors included (Vesubio #15).
- **Login and session hardening** (Vesubio #13, #16, #17, #18, #19, #21):
  - `Security\Password`: bcrypt that refuses passwords over 72 bytes instead of truncating them.
  - `Security\LoginThrottle`: counts the attempt before the password check (at most N verifications under concurrency), a block never extends itself, hashed keys, optional per-IP limit.
  - `Http\ClientIp` and `Request::clientIp()`: `X-Forwarded-For` only behind `request.trusted_proxies`; IPv4-mapped addresses normalized, IPv6 grouped by /64 for limits.
  - CSRF: `Security\Csrf` (session token, `metaTag()`), the `VerifyCsrfToken` middleware (alias `csrf`) and `request.csrf` (off by default); 419 on mismatch.
  - `Security\CredentialVersion` and the `RequireCredentialVersion` middleware end the sessions opened before a password change.
  - `Engeen.redact()`, `Engeen.redactKeys`, `Engeen.setCsrfToken()`.
- `App::onResponse()`: hooks that see every response, also error answers, and may replace it (Vesubio #27).

### Deprecated

- `ErrorResponder::reportUsing()`: it replaces every reporter, including the `error_log` default. Use `addReporter()`.

### Fixed

- `validateCommands()` rejected every `dialog` with `timer.callback` (it checked an undefined variable).
- `BelongsToTenant` let a forged instance (`exists = true` with another tenant's id) update or delete that tenant's row, and `Model::insert()` write any tenant: instance writes skip the global scope. See "Changed".

## 1.2.1 (2026-11-30)

### Security

- Requires `seba1rx/sessionadmin` ^3.0.2, which fixes three flaws of 3.0.1 and earlier: the id a visitor had before logging in became authenticated (session fixation), a logout in a request that rotated the id left the user logged in, and ids replaced by a rotation stayed authenticated after logout. **Empty the session store when deploying**: upgrading does not invalidate sessions that are already authenticated.
- `seba1rx/sessionadmin` 3.0.1: up to 3.0.0 every request of an existing session re-sent the session cookie with only `path=/`: no `HttpOnly`, no `Secure`, no `domain` (readable by JavaScript and sent over plain HTTP), and login (and logout, without `session.use_strict_mode`) sent two session cookies. Now each request sends exactly one, with `HttpOnly`, and `Secure` under HTTPS. This closes the first known issue of 1.2.0.

### Changed — check when upgrading

- `createUserSession()` throws `Seba1rx\SessionAdmin\Exceptions\SessionAdminException` when the id can not be replaced (e.g. output already sent) and does not log the user in; on a released session it throws `SessionReopenException`, as before. A session that was **already** authenticated (another user, or a password change) stays so: catch both exceptions, call `terminate()` and answer with a dialog.
- Logout, expiry and hijacking detection end with a new guest id, also without `session.use_strict_mode`. Random id rotation is off by default.
- The refreshed session cookie now has the same `domain` as PHP's. Browsers keep the old cookie (without `domain`) next to it until it expires (`session.sessionLifetime` after its last refresh), and may send it first. Expect some users to need to log in again right after the deploy.

### Known issues

- A request that carries the previous id and answers after a parallel login (or any `createUserSession()` call, e.g. after a password change) sends the old id back, and the browser loses the login. It affects slow read-only requests, late `write()` calls and requests queued behind the login. Do not fire parallel requests while logging in. The new session stays valid on the server.
- With random rotation enabled (`$rotationChance` > 0, off by default), a `write()` in a read-only route that was requested with a rotated id sends the new id to the holder of the old one. Keep rotation off.

## 1.2.0 (2026-11-28)

Built from what a real app (~330 routes, SPA on Engeen, file sessions, Apache + PHP 8.4 + opcache) reported after moving to 1.1. See [UPGRADE.md](UPGRADE.md) for the checklist.

### Added

- **Router index**: routes are indexed by method and segment count and sorted by literal count, so `match()` only looks at the routes that could match. Building the router with 330 routes went from ~7.7 ms to ~1.0 ms with the ambiguity check and ~0.5 ms without it (PHP 8.4, no Xdebug).
- `new Router($routes, checkAmbiguity: false)`, `Router::ambiguities()`, `assertUnambiguous()`, `setNotFoundController(?string)`, and `AmbiguityDetector` / `AmbiguousRoutesException` (with `pairs()`).
- **Console**: `route:check` (exit 1 on ambiguous pairs, for CI), `route:cache` and `route:clear` (`Routing\RouteCache`, invalidated by the mtime of `routes.php` and the files it includes). `route:list` shows ambiguous routes and the session mode. `Kernel::disable(...$patterns)` and `'disable' => []` in `config/console.php`.
- **Read-only session routes**: `->readOnlySession()`, group attribute `'session' => 'readonly'|'write'`, config `session.default_mode`. `ExhaustSessionAdmin` implements the new `Contracts\ReleasableSessionBlueprint` (`release()`, `reopen()`, `write(fn)`, `isReleased()`, `modifiedWhileReleased()`); `SessionReopenException`. `/health` and `/ready` are read-only.
- **Commands**: `script($js, replace: false)` accumulates, `Commands::reset()`, `Commands::toResponse(int $status = 200)`.
- **HTTP error layer**: `Exceptions\ErrorResponder` (`respond()`, `forStatus()`, `withoutRequest()`, `use()`, `reportUsing()`, `reset()`), `Http\ContentNegotiator` + `Http\ResponseFormat`, `Exceptions\HttpError`, `Exceptions\ErrorOptions`, `Contracts\ErrorRendererBlueprint` and the Json/Text/Commands/Html renderers in `Exceptions\Renderers\`.
- **HTTP exceptions**: `BadRequest`, `Unauthorized`, `Forbidden`, `NotFound`, `MethodNotAllowed`, `Conflict`, `UnprocessableEntity`, `TooManyRequests`, `ServiceUnavailable` (`…HttpException`, all extend `HttpException`). `HttpException::reason()` knows 406, 408, 410, 412 and 501.
- **Curtains** per status: `resources/html_curtains/{status}.html`, `4xx.html`, `5xx.html`, then `500.html`.
- `App::handle(): Response`, `App::maintenanceResponse()` / `constructionResponse()`; `enMantencion()` / `enConstruccion()` accept `?int $retryAfter` (config `maintenance.retry_after`).
- `Response::send(bool $withBody = true)`; `Response::json()` and `Response::error()` accept extra `json_encode` flags (`int $flags = 0`).
- `Http\Pipeline::aliases()` (read-only list of middleware aliases) and `Pipeline::resetAliases()` (back to the built-in aliases, for tests).
- `InteractsWithHttp::$negotiateErrorFormat` (default `false`: JSON errors as in 1.1; `true`: negotiated like production).
- **engeen.js**: `Engeen.request.onError(status, data)` (overridable; titles `Error {status}`, `Unexpected response` for a 2xx that is not JSON, `Network error`) and `Engeen.hasCommands(obj)`.
- Config keys: `routing.check_ambiguity`, `routing.not_found_controller`, `session.default_mode`, `request.legacy_null_as_empty_string`, `exception.dialog.title/text`, `maintenance.retry_after`.

### Fixed

- Errors of SPA requests sent by `engeen.js` (`X-Requested-With: fetch`) answered the HTML 500 page instead of commands, and the screen froze. They now answer commands with the real status; `log.error` has the `{text}` shape `engeen.js` expects.
- `engeen.js` no longer freezes on non-JSON or command-less error answers, nor on network errors.
- Successive `Commands::script()` calls overwrote each other.
- `Commands::includeScript()` and `includeCss()` never worked: they wrote `src`/`css` keys that `validateCommands()` rejected, failed with a list of URLs, deduplicated by file name (dropping `/a/app.js` when `/b/app.js` was added), and `engeen.js` had no handler for them. They now queue lists of unique URLs under `includeScript`/`includeCss`, and `engeen.js` loads them in order before running the other commands of the response (`Engeen.loadAssets()`; `executeCommands()` now returns a Promise).
- A status set earlier with `http_response_code()` leaked into the SPA answer; `HEAD` received a body.
- Remote addresses outside `access.allowed_remote_request_addresses` got a 500 (now 403).
- `request.ignore` entries with slashes (`'/assets'`, `'assets/'`, `'assets/vendor'`) never matched.
- `LogicException::__invoke()` passed `JSON_PARTIAL_OUTPUT_ON_ERROR` as the depth of `json_encode()`.
- Ambiguity messages showed random names of unnamed routes; they now show method, paths and actions.
- Stubs (`constants.php`, `templating/*.php`) build paths with `Support\Paths::base()` instead of `DOCUMENT_ROOT` / `rtrim(..., "public")` / `__DIR__`.
- `Env` docblock: `APP_ENV` is optional, `load()` never defines it, and a missing one counts as production.

### Known issues

- **Duplicated session cookie on login** (`seba1rx/sessionadmin`): `createUserSession()` sends two `Set-Cookie` headers for the session, the one from PHP (with `domain` and `HttpOnly`) and another one from `setSessionTime()` calling `setcookie()` (only `path`). Browsers may keep them as two cookies. It also happens in 1.1. To be fixed in `seba1rx/sessionadmin` (do not call `setcookie()` when the session is already active, or reuse the `session_get_cookie_params()` of PHP) and then raise the constraint in this package.
- **`dialog` timer callbacks are rejected:** `Commands::validateCommands()` checks an undefined variable for `timer.callback`, so any dialog with a timer callback throws. Also present in 1.1.

### Changed — check when upgrading

1. **Ambiguity check only in debug.** `App::init()` checks routes only with `debug.backend` (or `routing.check_ambiguity => true`), and never on a fresh route cache. Run `php bin/engeen route:check` in CI. `new Router()` still throws by default, now `AmbiguousRoutesException` (catchable as `\Exception`).
2. **Relaxed ambiguity rule.** Routes are ambiguous only when they also have the same number of literals: `/users/me` + `/users/{id}` are accepted (the literal one wins). Everything accepted before is still accepted.
3. **`Commands::script()` accumulates** (joined with `;\n`). Pass `replace: true` for the old behaviour.
4. **Statuses**:
   - the app NotFound controller answers **404** (was 200);
   - paths in `request.ignore` that reach PHP answer **404** (was an empty 200);
   - a remote address not allowed answers **403** `Forbidden` (was 500); the address is no longer in the message: it goes to `Log::warning('Remote address not allowed')` (and to `remote_address` with debug);
   - maintenance / construction answer **503 + Retry-After** (was 200; async clients now get the error in their format instead of `{"echo": html}`);
   - errors of SPA requests from `fetch` answer **commands with the real status** (was the HTML 500 page);
   - `HEAD` answers without body;
   - unknown paths and errors from clients without `Accept: text/html` (curl) answer plain text.
5. **jQuery clients**: with 4xx/5xx statuses `.fail()` runs instead of `.done()`. Use `.always()`, `.fail(xhr => run(xhr.responseJSON))`, or return `Response::json(Commands::all(), 200)` from the NotFound controller. `engeen.js` is not affected (copy the new one to `public/`).
6. **Errors handled by `App::run()` no longer reach the app's `set_exception_handler`.** Report them with `ErrorResponder::reportUsing(fn (\Throwable $e, Request $r) => ...)`.
7. **Error bodies of SPA requests**: `log.error` is `{text}` and `log.debug` is `{text: class, details: {message, class, file, line}}`. `request.ignore` entries are normalized and matched by whole leading segments.
8. `LogicException::__invoke()` and the global function `globalExceptionHandlerLogTrace()` are deprecated (removed in 2.0).
9. **Invalid UTF-8** in commands or error bodies (e.g. an exception message from a latin1 database) is replaced with U+FFFD and the answer is shown; before, the SPA answer was an empty 200. `Response::json()` of api controllers is unchanged (it still fails).
10. **`route:cache` skips `routes.php`.** While the cache is fresh, `routes.php` does not run, so its side effects (`Pipeline::alias()`, constants...) are lost. Register them in `bootstrap.php`; `route:cache` warns when `routes.php` registers aliases.
11. **Read-only routes release the session before the route middlewares.** Middlewares that write the session (rotating CSRF tokens, switching company) must use `app()->sessionManager->write()`, or the route must stay `write`.
12. **Config stub**: `exception.show_detail` is now `false` (true only in development: it shows internal messages in the SPA dialog and in the curtains).
13. **`InteractsWithHttp`** keeps the 1.1 error format (JSON, text for raw routes) by default; set `$negotiateErrorFormat = true` to test the production formats.
14. Async SPA answers keep a JSON object root (`{}` for no commands, as in 1.1). Curtains keep the 1.1 variables (`$t`, `$conf`, `$request`, `$debug`) and `500.html` still answers any status when there is no `{status}.html` / `4xx.html`.
15. `Router::addRouteIfMissing()` with the name of an existing route replaces it (as overwriting the route array did in 1.1); an existing path still returns `false`.
16. The route cache format is version 2 (`sources` keep mtime and size); a cache written by a 1.2 pre-release is ignored.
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
    Code that relied on `""` must read nulls explicitly; 1.2 adds a temporary flag:
    ```php
    // 1.0: {"note": null} → ''   ·   1.1+: null
    $note = (string) ($payload['note'] ?? '');
    // temporary: 'request' => ['legacy_null_as_empty_string' => true]
    ```
  - Nested arrays keep their structure (v1.0.5).
- **Unknown paths**: a POST or a JSON client on an unknown path gets a 404 response instead of the main template. A known path with the wrong method gets a 405. XHR requests still go to `App\Controllers\NotFound`, which is now optional.
- **`Router::direct()`** may return a `Response`. `App::run()` sends it.
- **Controllers** receive path params before the payload: `show($id, array $payload)`.
- **New routes**: `/health` and `/ready` exist unless the app already defines those paths. Disable them with `"health" => ["enabled" => false]`.
