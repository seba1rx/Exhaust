<?php

namespace Exhaust;

use Exhaust\Patterns\Singleton;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\VerifyCsrfToken;
use Exhaust\Tools\StringTool;
use Exhaust\Tools\MinifyTool;
use Exhaust\Facades\Templating\SmartyFacade;
use Exhaust\Facades\Templating\TwigFacade;
use Exhaust\Facades\Templating\PistonFacade;
use Exhaust\Facades\Templating\PlatesFacade;
use Exhaust\Facades\Templating\BladeFacade;
use Exhaust\Exceptions\LogicException;
use Exhaust\Routing\RouteCache;
use Exhaust\Routing\Router;
use Exhaust\Request\Request;
use Exhaust\Response\Commands;
use Exhaust\DB\DBConnection\DatabaseHandler;
use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\ForbiddenHttpException;
use Exhaust\Exceptions\Renderers\HtmlErrorRenderer;
use Exhaust\Http\ContentNegotiator;
use Exhaust\Http\ResponseFormat;
use Exhaust\Health\Health;
use Exhaust\Response\Response;
use Exhaust\Support\Paths;
use Exhaust\Logging\LogContext;
use Exhaust\Logging\Log;
use Exhaust\Queue\DatabaseState;
use Exhaust\Contracts\ReleasableSessionBlueprint;

final class App extends Singleton implements \JsonSerializable
{
    /**
     * Identifier for the app instance
     * @var string
     */
    public string $appid;

    /**
     * An object containing all the configuration in /conf.php
     * @var object
     */
    public Object $conf;

    /**
     * The instance of the session manager
     * @var \Exhaust\Session\ExhaustSessionAdmin
     */
    public $sessionManager;

    /**
     * The instance of the template engine to use
     * @var \Exhaust\Contracts\TemplateBlueprint
     */
    public $templateExhaust;

    /**
     * The request instance
     * @var \Exhaust\Request\Request
     */
    public $request;

    /**
     * The payload in the request instance
     * @var \stdClass
     */
    public $payload;

    /**
     * Holds the bool to indicate if the request should destroy the session and respond with a dialog
     * @var bool
     */
    public $terminate_session = false;

    /**
     * Holds the router instance
     * @var \Exhaust\Routing\Router
     */
    public $router;

    /**
     * Will hold the database link
     *
     * @var \Exhaust\DB\DBConnection\DatabaseHandler
     */
    public $dbLink;

    /**
     * Hooks registered with onResponse()
     * @var array<int, \Closure(Response, Request): (Response|null)>
     */
    private array $responseHooks = [];

    /**
     * Hooks registered with onTerminate()
     * @var array<int, \Closure(Response, Request): mixed>
     */
    private array $terminateHooks = [];

    /**
     * What json_encode(app()) prints: only the app id. $conf holds the database and mail
     * passwords and $dbLink the connection, so a view that dumps app() must not reveal them.
     *
     * @return array{appid: string|null}
     */
    public function jsonSerialize(): array
    {
        return ['appid' => $this->appid ?? null];
    }

    /**
     * What var_dump()/print_r() show: everything but the configuration and the database link
     * (read the configuration with conf()).
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $info = get_object_vars($this);
        foreach (['conf', 'dbLink'] as $hidden) {
            if (array_key_exists($hidden, $info)) {
                $info[$hidden] = '[hidden]';
            }
        }
        return $info;
    }

    /**
     * Builds the database link that App::init() stores in $dbLink, without connecting.
     *
     * The DatabaseHandler is a PHP 8.4 lazy proxy: the connection is opened the first time
     * the link is used (a method call or a property such as ->link), so requests that never
     * touch the database neither connect nor log a refused connection.
     *
     * @return DatabaseHandler an uninitialized lazy proxy of the default connection
     */
    public static function databaseLink(): DatabaseHandler
    {
        return (new \ReflectionClass(DatabaseHandler::class))
            ->newLazyProxy(static fn (): DatabaseHandler => new DatabaseHandler());
    }

    /**
     * Initialize values or properties in the singleton instance
     *
     * @return void the request, router, DB link and (unless headless) template engine are ready
     * @throws LogicException when a storage directory can not be created or written
     */
    public function init(): void
    {
        ## app id
        $this->appid = StringTool::generateRandomSerial();

        ## sets the Request
        $this->request = new Request();
        LogContext::set('request_id', $this->request->id());

        ## DB link (connects on first use, not on every request)
        $this->dbLink = self::databaseLink();

        ## router (requires the routes defined for this app)
        $this->router = $this->loadRouter();

        ## template engine (skipped in headless / API-only apps)
        if (!$this->isHeadless()) {
            $this->ensureStorageDirectories();
            $this->templateExhaust = $this->getTemplateExhaustInstance();
            $this->templateExhaust->addGlobal(name: 'DEBUG_FRONTEND', value: DEBUG_FRONTEND);
        }
    }

    /**
     * Builds the router from the route cache (route:cache) while it is fresh,
     * or from config/routes.php.
     *
     * A cached route file was already checked by route:cache, so the
     * ambiguity check only runs on routes.php.
     *
     * @return Router with the built-in health routes and the not-found controller
     * @throws \Exhaust\Routing\AmbiguousRoutesException when routes.php is ambiguous and the check is on
     */
    private function loadRouter(): Router
    {
        $cached = RouteCache::read(Paths::storage('cache/routes.php'));
        $routes = $cached ?? require Paths::config('routes.php');

        $router = new Router(routes: $routes, checkAmbiguity: $cached === null && $this->shouldCheckRoutes());
        $router->setNotFoundController($this->notFoundController());
        Health::registerRoutes($router, $this->conf->health ?? null);
        return $router;
    }

    /**
     * Tells whether the router must check for ambiguous routes on every request.
     *
     * The check costs a few milliseconds per request, so it follows
     * debug.backend unless routing.check_ambiguity says otherwise; production
     * relies on `route:check` in CI.
     *
     * @return bool
     */
    private function shouldCheckRoutes(): bool
    {
        return (bool) ($this->conf->routing->check_ambiguity ?? $this->conf->debug->backend ?? false);
    }

    /**
     * Returns the controller that answers unmatched async SPA requests.
     *
     * @return string|null routing.not_found_controller (an explicit null disables it), or the default class
     */
    private function notFoundController(): ?string
    {
        $routing = $this->conf->routing ?? null;
        if (is_object($routing) && property_exists($routing, 'not_found_controller')) {
            return $routing->not_found_controller;
        }
        return Router::DEFAULT_NOT_FOUND_CONTROLLER;
    }

    /**
     * Tells whether the app runs without template engine (config "headless" => true).
     *
     * In headless mode every request is dispatched straight to its controller
     * like an api route, and no template engine or front assets are loaded.
     *
     * @return bool
     */
    public function isHeadless(): bool
    {
        return (bool) ($this->conf->headless ?? false);
    }

    /**
     * Creates the template compilation/cache directories when missing and
     * checks they are writable, so a permission problem fails with a clear
     * message instead of a generic 500 from the template engine.
     *
     * @return void the directories exist and are writable
     * @throws LogicException when a directory can not be created or written
     */
    public function ensureStorageDirectories(): void
    {
        $tplConf = $this->conf->template_engine->configuration ?? null;
        $dirs = [];
        foreach (['pathToCompilation', 'pathToCache'] as $key) {
            if (!empty($tplConf->{$key})) {
                $dirs[] = Paths::base((string) $tplConf->{$key});
            }
        }

        foreach ($dirs as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new LogicException("No se pudo crear el directorio '{$dir}'. Verifica que el usuario de PHP (" . self::phpUser() . ") tenga permisos de escritura sobre su carpeta padre.");
            }
            if (!is_writable($dir)) {
                throw new LogicException("El directorio '{$dir}' no tiene permisos de escritura para el usuario de PHP (" . self::phpUser() . "). Ej: chown -R www-data:www-data storage/");
            }
        }
    }

    /**
     * Returns the name of the OS user running PHP, for error messages.
     *
     * @return string
     */
    private static function phpUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && isset($info['name'])) {
                return $info['name'];
            }
        }
        return (string) get_current_user();
    }

    /**
     * Load the configuration into the App instance
     *
     * @param array $conf
     * @return void
     */
    public function loadconfiguration(array $conf): void
    {
        $this->appid = StringTool::generateRandomSerial();
        if(gettype($conf) == "array"){
            $this->conf = $this->toObject($conf);
            $this->checkconf();
        }
        $this->createConstants();
    }

    /**
     * Converts the given array into object
     *
     * @param array $arg
     * @return object
     */
    private function toObject(array $arg): object
    {
        return json_decode(json_encode($arg));
    }

    /**
     * Check the app conf data
     *
     * @return void
     */
    private function checkconf(): void
    {
        $tplConfig = $this->conf->template_engine->configuration;
        // the config/templating/*.php files build "{$base_path}/{$path}": drop the leading slash
        // of every template path (any engine) so the result has no "//"
        foreach (['pathToTemplates', 'pathToFrameworkTemplates', 'pathToCompilation', 'pathToCache'] as $key) {
            if (isset($tplConfig->$key) && is_string($tplConfig->$key)) {
                $tplConfig->$key = ltrim($tplConfig->$key, "/");
            }
        }
    }

    /**
     * Creates constants
     *
     * @return void
     */
    private function createConstants(): void
    {
        define( constant_name: 'DEBUG_FRONTEND', value: $this->conf->debug->frontend ?? FALSE);
        define( constant_name: 'DEBUG_BACKEND', value: $this->conf->debug->backend ?? FALSE);
        define( constant_name: 'DEBUG_DATABASE', value: $this->conf->debug->database ?? FALSE);

        foreach($this->conf->constants as $name => $value){
            define($name, $value);
        }
    }

    /**
     * Wrapper arround template engine render method,
     * will minify the html content according to configuration
     *
     * @param string $template - the template to load
     * @param array $context - the vars to pass to the template
     * @return string
     * @throws LogicException
     */
    public function render(string $template, array $context = []): string
    {
        if(is_null($this->templateExhaust)){
            throw new LogicException("No template engine set, check configuration");
        }

        $html = $this->templateExhaust->render(
            name: $template,
            context: $context
        );

        if($this->conf->template_engine->configuration->shouldMinifyOutput){
            return MinifyTool::html($html);
        }

        return $html;
    }

    /**
     * Answers the request with the "under maintenance" page: status 503 and Retry-After.
     *
     * @param int|null $retryAfter seconds for Retry-After; null reads maintenance.retry_after
     * @return void the response is written to the output
     */
    public function enMantencion(?int $retryAfter = null): void
    {
        $this->sendUnavailable(fn (): Response => $this->maintenanceResponse($retryAfter));
    }

    /**
     * Answers the request with the "under construction" page: status 503 and Retry-After.
     *
     * @param int|null $retryAfter seconds for Retry-After; null reads maintenance.retry_after
     * @return void the response is written to the output
     */
    public function enConstruccion(?int $retryAfter = null): void
    {
        $this->sendUnavailable(fn (): Response => $this->constructionResponse($retryAfter));
    }

    /**
     * Builds the "under maintenance" answer without sending it (see enMantencion()).
     *
     * Browsers get the resources/html_curtains/maintainance.html curtain (see
     * unavailableResponse()); async, JSON and other clients get the 503 error in their format.
     *
     * @param int|null $retryAfter seconds for Retry-After; null reads maintenance.retry_after
     * @return Response
     * @throws \Throwable whatever the curtain throws
     */
    public function maintenanceResponse(?int $retryAfter = null): Response
    {
        return $this->unavailableResponse('maintainance.html', 'Under maintenance', $retryAfter);
    }

    /**
     * Builds the "under construction" answer without sending it (see enConstruccion()).
     *
     * Browsers get the resources/html_curtains/construction.html curtain.
     *
     * @param int|null $retryAfter seconds for Retry-After; null reads maintenance.retry_after
     * @return Response
     * @throws \Throwable whatever the curtain throws
     */
    public function constructionResponse(?int $retryAfter = null): Response
    {
        return $this->unavailableResponse('construction.html', 'Under construction', $retryAfter);
    }

    /**
     * Builds a 503 answer: the curtain for browsers, the negotiated error otherwise.
     *
     * The curtain is a PHP file run like the error curtains (HtmlErrorRenderer), never
     * through the template engine (Twig refused its absolute path). It sees $status (503),
     * $message, $retryAfter (int|null), $request and $conf. Looked up in CURTAINS when the
     * app defines it, then in resources/html_curtains/; without one the body is a minimal
     * <h1>503 Service Unavailable</h1>. Being run as PHP, a curtain that starts with <?xml fails
     * when short_open_tag is On: print that line with <?= '<?xml ...?>' ?>.
     *
     * @param string $curtain file name, e.g. maintainance.html
     * @param string $message client-safe message
     * @param int|null $retryAfter seconds for Retry-After; null reads maintenance.retry_after
     * @return Response
     * @throws \Throwable whatever the curtain throws (its buffer is discarded)
     */
    private function unavailableResponse(string $curtain, string $message, ?int $retryAfter): Response
    {
        $this->request ??= new Request();
        $configured = $this->conf->maintenance->retry_after ?? null;
        $retryAfter ??= $configured === null ? null : (int) $configured;
        $options = $this->errorOptions();
        $headers = $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter];

        // forStatus() and not respond(): a planned 503 is not a server error worth reporting on every request
        if (ContentNegotiator::for($this->request, $options->headless) !== ResponseFormat::Html) {
            return ErrorResponder::forStatus(503, $this->request, $message, $headers, $options);
        }

        $file = self::findUnavailableCurtain($curtain);
        $html = $file === null
            ? HtmlErrorRenderer::minimal(503)
            : self::runUnavailableCurtain($file, $message, $retryAfter, $this->request, $this->conf ?? null);

        return Response::html($html, 503)->withHeaders($headers);
    }

    /**
     * Finds a maintenance/construction curtain.
     *
     * @param string $name file name, e.g. maintainance.html
     * @return string|null absolute path, null when the app has none
     */
    private static function findUnavailableCurtain(string $name): ?string
    {
        $dirs = defined('CURTAINS') ? [(string) constant('CURTAINS')] : [];
        $dirs[] = Paths::base('resources/html_curtains');
        foreach ($dirs as $dir) {
            $file = rtrim($dir, '/') . '/' . basename($name);
            if (is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Runs a maintenance/construction curtain and captures its output.
     *
     * @param string $__file absolute path of the curtain
     * @param string $message client-safe message
     * @param int|null $retryAfter seconds for Retry-After
     * @param Request $request
     * @param object|null $conf
     * @return string the HTML
     * @throws \Throwable whatever the curtain throws (its buffer is discarded)
     */
    private static function runUnavailableCurtain(string $__file, string $message, ?int $retryAfter, Request $request, ?object $conf): string
    {
        $status = 503;
        ob_start();
        try {
            require $__file;
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    /**
     * Sends a 503 answer, or the error raised while building it.
     *
     * @param callable(): Response $build
     * @return void the response is written to the output
     */
    private function sendUnavailable(callable $build): void
    {
        try {
            $response = $build();
        } catch (\Throwable $e) {
            $response = $this->errorResponse($e);
        }
        $response->send(withBody: !$this->isHeadRequest());
    }

    /**
     * This is the main app function: handles the request and sends the response.
     *
     * @return void the response is written to the output (without body for HEAD)
     */
    public function run(): void
    {
        ErrorResponder::warnIfHandlerIsBypassed();
        $response = $this->handle();
        $response->send(withBody: !$this->isHeadRequest());
        $this->warnAboutDiscardedSessionWrites();
        $this->terminate($response);
    }

    /**
     * Registers a hook that runs after the response was sent to the client.
     *
     *   app()->onTerminate(fn () => $publisher->flush());   // publish without delaying the answer
     *
     * Work that must not delay the user goes here: publishing to a websocket server, warming a
     * cache, sending a mail already committed to the database. A transaction the request left
     * open (a controller that threw between beginTransaction() and commit()) is rolled back first
     * and logged, so a hook never sees uncommitted data.
     *
     * When at least one hook is registered, run() finishes the request before calling them: the
     * session is closed (a plain write to $_SESSION is not saved; to write it, use
     * app()->sessionManager->write()) and, under PHP-FPM or LiteSpeed, the connection is closed,
     * so the client already has its answer. Under php -S and mod_php the client waits until the
     * hooks end. Hooks run in registration order, once; one that throws is reported and the next
     * one still runs. A hook may register another one: it runs after the current ones.
     *
     * @param callable(Response, Request): mixed $hook receives the response that was sent
     * @return void the hook runs after the response of the current request
     */
    public function onTerminate(callable $hook): void
    {
        $this->terminateHooks[] = \Closure::fromCallable($hook);
    }

    /**
     * Finishes the request and runs the onTerminate() hooks (called by run()).
     *
     * Call it yourself only when you send the response of handle() without run(). With hooks it
     * rolls back every open transaction, also one you opened around the call (a test that wraps
     * the request in a transaction): call it outside of it.
     *
     * @param Response $response the response that was sent
     * @return void the hooks ran and were cleared; nothing happens without hooks
     */
    public function terminate(Response $response): void
    {
        if ($this->terminateHooks === []) {
            return;
        }
        $this->finishRequest();
        while ($this->terminateHooks !== []) {
            // before every hook: neither the request nor an earlier hook may leave one open
            if ((new DatabaseState(remember: false))->rollBack()) {
                Log::warning('A transaction left open was rolled back before a terminate hook', [
                    'request_id' => $this->request->id(),
                    'path' => (string) $this->request->uri->path,
                ]);
            }
            $hook = array_shift($this->terminateHooks);
            try {
                $hook($response, $this->request);
            } catch (\Throwable $e) {
                ErrorResponder::report($e, $this->request, $this->errorOptions());
            }
        }
    }

    /**
     * Closes the session and, when the SAPI allows it, the connection to the client.
     *
     * The session goes first: a hook that runs for seconds must not hold the session lock and
     * block the next request of the same user.
     *
     * @return void the client has its answer (PHP-FPM, LiteSpeed) and the session lock is free
     */
    private function finishRequest(): void
    {
        if ($this->sessionManager instanceof ReleasableSessionBlueprint) {
            $this->sessionManager->release();
        } elseif (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            \fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            \litespeed_finish_request();
        }
    }

    /**
     * Handles the current request and returns its Response without sending it.
     *
     * Every outcome is a Response with an explicit status, so a status set
     * earlier with http_response_code() never leaks into the answer. Errors
     * become the ErrorResponder answer in the negotiated format (see the
     * status table in the README). Paths of request.ignore answer 404.
     *
     * @return Response
     */
    public function handle(): Response
    {
        if ($this->request->shouldBeIgnored) {
            return $this->afterResponse(ErrorResponder::forStatus(404, $this->request, options: $this->errorOptions()));
        }

        try {
            $response = $this->dispatchRequest();
        } catch (\Throwable $e) {
            $response = $this->errorResponse($e);
        }
        return $this->afterResponse($response);
    }

    /**
     * Registers a hook that sees every response before it is sent (also error answers).
     *
     *   app()->onResponse(fn (Response $r, Request $q) => $r->getStatus() >= 400 ? audit($q, $r->getJson()) : null);
     *
     * A hook may return a Response to replace the current one, or null to keep it. Hooks run
     * in registration order; one that throws is reported and skipped.
     *
     * @param callable(Response, Request): (Response|null) $hook
     * @return void the hook runs for every request handled from now on
     */
    public function onResponse(callable $hook): void
    {
        $this->responseHooks[] = \Closure::fromCallable($hook);
    }

    /**
     * Adds the headers of Commands::header() and of noStore() routes, then runs the response hooks.
     *
     * @param Response $response
     * @return Response the response to send
     */
    private function afterResponse(Response $response): Response
    {
        $response->withHeaders(Commands::headers());
        if (!empty($this->request->route['no_store'])) {
            $response->withHeaders(['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'Expires' => '0']);
        }
        foreach ($this->responseHooks as $hook) {
            try {
                $replacement = $hook($response, $this->request);
            } catch (\Throwable $e) {
                ErrorResponder::report($e, $this->request, $this->errorOptions());
                continue;
            }
            if ($replacement instanceof Response) {
                $response = $replacement;
            }
        }
        return $response;
    }

    /**
     * Routes the request and turns the result into a Response.
     *
     * - api/raw routes, headless mode, and non-navigation clients hitting an
     *   unknown path are dispatched straight to the controller (or 404/405).
     * - async SPA requests get the controller's commands as JSON.
     * - browser navigation gets the main template (also for unknown GET paths,
     *   so SPA deep links load the app).
     *
     * @return Response
     * @throws \Throwable whatever the validators, middlewares or controller throw
     */
    private function dispatchRequest(): Response
    {
        ## the route is matched first so errors below know the route type
        $route = $this->router->match($this->request->getRequestMethod(), (string) $this->request->uri->path);
        $this->request->route = $route;
        $this->request->routeParams = $route['params'] ?? [];

        ## validates remote address is allowed
        $this->validateRemoteAddress();

        ## if app uses jwt token then tries to validate it
        $this->validateJwtToken();

        ## read-only routes release the session lock before the controller
        $this->applySessionMode($route);

        ## request.csrf protects every SPA route (api/raw clients authenticate otherwise)
        if ($route !== null && ($route['type'] ?? 'spa') === 'spa' && (bool) ($this->conf->request->csrf ?? false)
            && !VerifyCsrfToken::passes($this->request)) {
            throw new HttpException(419, 'The page expired, reload it and try again');
        }

        if ($this->isDirect($route)) {
            return self::toResponse($this->router->dispatch($this->request));
        }
        if ($this->request->isAsync()) {
            return $this->sendXHRResponse($this->router->dispatch($this->request));
        }
        return $this->sendHTTPResponse($this->render($this->conf->template_engine->default->main));
    }

    /**
     * Tells whether the request skips the SPA flow and goes straight to the controller.
     *
     * @param array<string, mixed>|null $route the matched route
     * @return bool
     */
    private function isDirect(?array $route): bool
    {
        return $this->isHeadless()
            || ($route !== null && $this->request->isApiRoute())
            // nothing under an API prefix gets the SPA shell (it needs a session) or its commands
            || $this->request->isApiPath()
            // nothing to render for a webhook/JSON client hitting an unknown path: answer 404/405
            || ($route === null && $this->request->isNavigation()
                && (!in_array($this->request->getRequestMethod(), ['GET', 'HEAD'], true) || $this->request->wantsJson()));
    }

    /**
     * Tells whether what a matched controller returns is sent as SPA commands (the same decision
     * dispatchRequest() makes), and not as the data of an API.
     *
     * @param Request $request with its matched route
     *
     * @return bool
     */
    public function answersWithCommands(Request $request): bool
    {
        return !$this->isHeadless() && !$request->isApiRoute() && !$request->isApiPath() && $request->isAsync();
    }

    /**
     * Tells whether the bootstrap starts the PHP session for a request: not under request.api_prefixes,
     * so an API client is not handed a session cookie
     *
     * @param Request $request
     *
     * @return bool
     */
    public static function usesSession(Request $request): bool
    {
        return !$request->isApiPath();
    }

    /**
     * Normalizes what a controller returned into a Response.
     *
     * Response → as is; null → 204; string → text/plain; anything else → JSON.
     *
     * @param mixed $result
     * @return Response
     */
    public static function toResponse(mixed $result): Response
    {
        return match (true) {
            $result instanceof Response => $result,
            $result === null => Response::noContent(),
            is_string($result) => Response::text($result),
            default => Response::json($result),
        };
    }

    /**
     * Builds the answer of an error with the app's error options.
     *
     * @param \Throwable $e
     * @return Response
     */
    private function errorResponse(\Throwable $e): Response
    {
        return ErrorResponder::respond($e, $this->request, $this->errorOptions());
    }

    /**
     * Reads the error options from the configuration.
     *
     * @return ErrorOptions
     */
    private function errorOptions(): ErrorOptions
    {
        return ErrorOptions::fromConfig($this->conf ?? null);
    }

    /**
     * Tells whether the request is a HEAD request (answered without body).
     *
     * @return bool
     */
    private function isHeadRequest(): bool
    {
        return $this->request->getRequestMethod() === 'HEAD';
    }

    /**
     * Wraps a full HTML page.
     *
     * @param string $html
     * @param int $status
     * @return Response
     */
    private function sendHTTPResponse(string $html, int $status = 200): Response
    {
        return Response::html($html, $status)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * Wraps the result of an async SPA controller.
     *
     * @param mixed $result Commands array, or a Response/string/null (see toResponse())
     * @return Response
     * @throws \Exception when the commands are not valid
     */
    private function sendXHRResponse(mixed $result): Response
    {
        if (!is_array($result)) {
            return self::toResponse($result);
        }
        // root object ({} for no commands, e.g. an expired session) and invalid UTF-8 replaced instead of a 500
        return Response::json((object) Commands::validateCommands($result), 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Returns the session mode of a route.
     *
     * @param array<string, mixed>|null $route the matched route, null when nothing matched
     * @return string 'readonly' or 'write': the route's mode, else session.default_mode, else 'write' (unknown values count as 'write')
     */
    private function sessionModeFor(?array $route): string
    {
        $mode = $route['session'] ?? $this->conf->session->default_mode ?? 'write';
        return $mode === 'readonly' ? 'readonly' : 'write';
    }

    /**
     * Releases the session lock when the route is read-only, so parallel
     * requests of the same user are not serialized by PHP's session file lock.
     *
     * @param array<string, mixed>|null $route the matched route
     * @return void the session is released for read-only routes; nothing changes otherwise
     */
    private function applySessionMode(?array $route): void
    {
        if (self::usesSession($this->request) && $this->sessionManager instanceof ReleasableSessionBlueprint && $this->sessionModeFor($route) === 'readonly') {
            $this->sessionManager->release();
        }
    }

    /**
     * Warns in debug when a read-only route wrote to the session after it was
     * released: those changes were silently discarded.
     *
     * @return void a warning is logged when that happened
     */
    private function warnAboutDiscardedSessionWrites(): void
    {
        if (!($this->conf->debug->backend ?? false)
            || !$this->sessionManager instanceof ReleasableSessionBlueprint
            || !$this->sessionManager->modifiedWhileReleased()) {
            return;
        }

        Log::warning('Session written after release on a readonly route; changes were discarded', [
            'method' => $this->request->getRequestMethod(),
            'path' => (string) $this->request->uri->path,
            'route' => $this->request->route['path'] ?? null,
            'hint' => 'wrap the write in app()->sessionManager->write(fn () => ...) or mark the route readOnlySession(false)',
        ]);
    }

    /**
     * Validates if the remote request address is in the allowed remotes (see config.php access section)
     *
     * @return void returns normally when the address is allowed (or the check is off)
     * @throws ForbiddenHttpException 403 when the address is not allowed
     */
    private function validateRemoteAddress(): void
    {
        if($this->conf->access->validate_remote_request_address ?? false){
            $remoteIp = $this->request->getRemoteAddress();
            if(!in_array($remoteIp, (array)$this->conf->access->allowed_remote_request_addresses)){
                // the address goes to the log, not to the client (only with debug, as a detail)
                Log::warning('Remote address not allowed', ['ip' => $remoteIp, 'request_id' => $this->request->id()]);
                $details = ($this->conf->debug->backend ?? false) ? ['remote_address' => $remoteIp] : [];
                throw new ForbiddenHttpException('Forbidden', $details);
            }
        }
    }

    /**
     * If app uses jwt token then tries to validate it, storing the resolved token in conf->jwt->token
     *
     * @return void
     */
    private function validateJwtToken(): void
    {
        if($this->conf->jwt->uses_token ?? false){
            $this->conf->jwt->token = $this->getBearerToken();
        }
    }

    /**
     * Get access token from the Authorization header in the request
     * (null if bearer authorization header not found)
     * https://stackoverflow.com/questions/40582161/how-to-properly-use-bearer-tokens
     *
     * @return string|null
     */
    private function getBearerToken(): string|null
    {
        $headers = $this->getAuthorizationHeader();
        if (!empty($headers)) {
            if (preg_match('/Bearer\s(\S+)/', $headers, $matches)) {
                return $matches[1];
            }
        }
        return null;
    }

    /**
     * Get the Authorization header from the request, checking common server variables
     * and falling back to apache_request_headers() when available.
     * https://stackoverflow.com/questions/40582161/how-to-properly-use-bearer-tokens
     *
     * @return string|null
     */
    private function getAuthorizationHeader(): string|null
    {
        $headers = null;
        if (isset($_SERVER['Authorization'])) {
            $headers = trim($_SERVER["Authorization"]);
        } else if (isset($_SERVER['HTTP_AUTHORIZATION'])) { //Nginx or fast CGI
            $headers = trim($_SERVER["HTTP_AUTHORIZATION"]);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            // Server-side fix for bug in old Android versions (a nice side-effect of this fix means we don't care about capitalization for Authorization)
            $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));
            if (isset($requestHeaders['Authorization'])) {
                $headers = trim($requestHeaders['Authorization']);
            }
        }
        return $headers;
    }

    /**
     * Creates the template engine instance and returns it
     * according to config/config.php template_engine->use
     *
     * @return void
     */
    private function getTemplateExhaustInstance(): \Exhaust\Contracts\TemplateBlueprint
    {
        $engine = $this->conf->template_engine->use;
        $instance = null;
        switch($engine){
            case "twig":
                $instance = new TwigFacade();
                break;
            case "smarty":
                $instance = new SmartyFacade();
                break;
            case "piston":
                $instance = new PistonFacade();
                break;
            case "plates":
                $instance = new PlatesFacade();
                break;
            case "blade":
                $instance = new BladeFacade();
                break;
            default: throw new LogicException("Template engine not identified, could not create the object");
        }
        return $instance;
    }
}