<?php

namespace Exhaust;

use Exhaust\Patterns\Singleton;
use Exhaust\Tools\StringTool;
use Exhaust\Tools\MinifyTool;
use Exhaust\Tools\CastingTool;
use Exhaust\Facades\Templating\SmartyFacade;
use Exhaust\Facades\Templating\TwigFacade;
use Exhaust\Facades\Templating\PistonFacade;
use Exhaust\Facades\Templating\PlatesFacade;
use Exhaust\Facades\Templating\BladeFacade;
use Exhaust\Exceptions\LogicException;
use Exhaust\Routing\Router;
use Exhaust\Request\Request;
use Exhaust\Response\Commands;
use Exhaust\DB\DBConnection\DatabaseHandler;
use Exhaust\Exceptions\ExceptionRenderer;
use Exhaust\Health\Health;
use Exhaust\Response\Response;
use Exhaust\Support\Paths;
use Exhaust\Logging\LogContext;

final class App extends Singleton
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
     * Holds the commands that will be sent to the frontend to be executed
     * @var object
     */
    private $validatedCommands;

    /**
     * Will hold the database link
     *
     * @var \Exhaust\DB\DBConnection\DatabaseHandler
     */
    public $dbLink;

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

        ## prepare empty commands
        $this->validatedCommands = new \stdClass;

        ## DB link
        $this->dbLink = new DatabaseHandler();

        ## router (requires the routes defined for this app)
        $routes = require Paths::config('routes.php');
        $this->router = new Router(routes: $routes);
        Health::registerRoutes($this->router, $this->conf->health ?? null);

        ## template engine (skipped in headless / API-only apps)
        if (!$this->isHeadless()) {
            $this->ensureStorageDirectories();
            $this->templateExhaust = $this->getTemplateExhaustInstance();
            $this->templateExhaust->addGlobal(name: 'DEBUG_FRONTEND', value: DEBUG_FRONTEND);
        }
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
        $templateExhaustToUse = $this->conf->template_engine->use;
        $tplConfig = $this->conf->template_engine->configuration;
        if($templateExhaustToUse == "twig"){
            // check the twig parameters:
            // remove the starting slash for convenience to use it concatenating it with a readable slash in in a string in bootstrap.php
            if(str_starts_with($tplConfig->pathToTemplates, "/")){
                $tplConfig->pathToTemplates = ltrim($tplConfig->pathToTemplates, "/");
            }
            if(str_starts_with($tplConfig->pathToCompilation, "/")){
                $tplConfig->pathToCompilation = ltrim($tplConfig->pathToCompilation, "/");
            }
        }elseif($templateExhaustToUse == "piston"){
            // TODO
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
     * Loads the html "maintainance" courtain
     * @return void
     */
    public function enMantencion(): void
    {
        $request = new Request();
        $this->request = $request;

        $html = $this->render(CURTAINS."/maintainance.html");

        if($this->conf->template_engine->configuration->shouldMinifyOutput){
            $html = MinifyTool::html($html);
        }

        Commands::echo(html: $html);
        $commands = Commands::all();
        Commands::validateCommands($commands);
        $this->validatedCommands = CastingTool::arrayToObject($commands);

        $this->sendResponse();
    }

     /**
     * Loads the html "under construction" courtain
     * @return void
     */
    public function enConstruccion(): void
    {
        $request = new Request();
        $this->request = $request;

        $html = $this->render(CURTAINS."/construction.html");

        if($this->conf->template_engine->configuration->shouldMinifyOutput){
            $html = MinifyTool::html($html);
        }

        Commands::echo(html: $html);
        $commands = Commands::all();
        Commands::validateCommands($commands);
        $this->validatedCommands = CastingTool::arrayToObject($commands);

        $this->sendResponse();
    }

     /**
     * This is the main app function, this method does the following:
     * + handles the request
     * + routes the request to the controller
     * + sends the response back to the client
     *
     * api/raw routes (and every route in headless mode) skip the SPA flow:
     * they reach the controller whatever the headers, and its Response is sent.
     *
     * @return void the response is written to the output
     */
    public function run(): void
    {
        if(!$this->request->shouldBeIgnored){

            ## the route is matched first so errors below know the route type
            $route = $this->router->match($this->request->getRequestMethod(), (string) $this->request->uri->path);
            $this->request->route = $route;
            $this->request->routeParams = $route['params'] ?? [];

            ## validates remote address is allowed
            $this->validateRemoteAddress();

            ## if app uses jwt token then tries to validate it
            $this->validateJwtToken();

            $isDirect = $this->isHeadless()
                || ($route !== null && $this->request->isApiRoute())
                // nothing to render for a webhook/JSON client hitting an unknown path: answer 404/405
                || ($route === null && $this->request->isNavigation()
                    && (!in_array($this->request->getRequestMethod(), ['GET', 'HEAD'], true) || $this->request->wantsJson()));

            if ($isDirect) {
                $this->dispatchDirect();
                return;
            }

            $commands = [];
            if($this->request->isAsync()){

                // routes the action to the controller
                $commands = $this->router->direct();
                if (!is_array($commands)) {
                    self::toResponse($commands)->send();
                    return;
                }
            }elseif($this->request->isNavigation()){

                // echoes to the front controller
                $main = $this->conf->template_engine->default->main;
                // $main = "/landing_page/landing.html.twig";
                $html = $this->render($main);
                Commands::echo($html);
                $commands = Commands::all();

            }else{
                throw new LogicException("Tipo de request no identificado");
            }

            // validates the commands
            Commands::validateCommands($commands);
            $this->validatedCommands = CastingTool::arrayToObject($commands);

            // delegate the  to the method depending on the type of request
            $this->sendResponse();
        }
    }

    /**
     * Dispatches the request straight to its controller and sends the result.
     *
     * Errors on api/raw routes become JSON/text error responses here, so the
     * status code is right even before the global handler runs.
     *
     * @return void the response is written to the output
     * @throws \Throwable errors of non-api routes are rethrown to the global handler
     */
    private function dispatchDirect(): void
    {
        try {
            $result = $this->router->dispatch($this->request);
        } catch (\Throwable $e) {
            if (!$this->request->isApiRoute() && !$this->isHeadless()) {
                throw $e;
            }
            ExceptionRenderer::render(
                $e,
                $this->request,
                (bool) ($this->conf->debug->backend ?? false),
                (bool) ($this->conf->exception->show_trace ?? false)
            )->send();
            return;
        }

        self::toResponse($result)->send();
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
     * Sends back the response to the client
     * @return void the commands are echoed as HTML or JSON
     */
    private function sendResponse(): void
    {
        if($this->request->isNavigation()){
            echo $this->sendHTTPResponse();
        }elseif($this->request->isAsync()){
            echo $this->sendXHRResponse();
        }else{
            throw new LogicException("El sistema no pudo construir una respuesta a la solicitud");
        }
    }

    /**
     * Returns the HTTP response as html string
     * @return string
     * @throws LogicException
     */
    private function sendHTTPResponse(): string
    {
        if(!isset($this->validatedCommands->echo)){
            throw new LogicException("No se ha encontrado una respuesta en el comando echo");
        }
        header('Content-Type: text/html; charset=UTF-8');
        return $this->validatedCommands->echo;
    }

    /**
     * Returns the XHR response as a json string
     * @return string
     * @throws LogicException
     */
    private function sendXHRResponse(): string
    {
        if(empty($this->validatedCommands)){
            throw new LogicException("No hay comandos preparados para ser ejecutados por el front end");
        }

        header('Content-Type: application/json; charset=utf-8');
        return json_encode($this->validatedCommands);
    }

    /**
     * Validates if the remote request address is in the allowed remotes (see config.php access section)
     *
     * @throws \Exception
     * @return void
     */
    private function validateRemoteAddress(): void
    {
        if($this->conf->access->validate_remote_request_address ?? false){
            $remoteIp = $this->request->getRemoteAddress();
            if(!in_array($remoteIp, (array)$this->conf->access->allowed_remote_request_addresses)){
                throw new \Exception('El origen de su solicitud no tiene permitido el acceso a la app ('. $remoteIp .')');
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