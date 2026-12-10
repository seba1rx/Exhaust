<?php
return [
    "debug" => [
        /**
         * This var allows you to enable a log debug in javascript.
         * It will print to console.log the data used to create the request
         * and each command in the response that the application will handle
         *
         * @see public/assets/js/Exhaust.js
         */
        "frontend" => false,
        /**
         * This var allows you to enable the inclusion of relevant data
         * in the response object related to the execution and handling
         * in the backend of the request
         */
        "backend" => false,
        /**
         * This var allows you to activate/deactivate the DB logging.
         * if activated, the queries executed during the request
         * will be added to the response
         */
        "database" => false,
    ],
    /**
     * Exception and Error
     */
    "exception" => [
        /**
         * true only in development: shows the message of unexpected errors
         * (internal messages) in the SPA error dialog and in the HTML
         * curtains. api/raw clients only see it with debug.backend.
         */
        "show_detail" => false,
        /**
         * Adds the stack trace to the error log (and, with debug.backend, to
         * the error body).
         */
        "show_trace" => true,
        /**
         * Error dialog of async SPA requests. Placeholders: {status},
         * {reason}, {message}. text null = '{message}', or "Contact the
         * system manager or try again" for a hidden server error.
         */
        "dialog" => [
            "title" => "{reason}",
            "text" => null,
        ],
    ],
    /**
     * Routing
     */
    "routing" => [
        /**
         * Checks for ambiguous routes on every request (a few ms with
         * hundreds of routes). null follows debug.backend. Run
         * `php bin/engeen route:check` in CI and `route:cache` on deploy.
         */
        "check_ambiguity" => null,
        /**
         * Invokable controller answering async SPA requests to unknown
         * paths; its commands are sent with status 404 (return a Response
         * to choose another status). null answers with the default 404 dialog.
         */
        "not_found_controller" => "App\\Controllers\\NotFound",
    ],
    /**
     * Session configuration
     */
    "session" => [
        'sessionLifetime' => 1800,
        /**
         * Session cookie. null lets sessionadmin decide:
         * + secure: Secure flag when the request is HTTPS, or X-Forwarded-Proto https
         *   from one of request.trusted_proxies (a load balancer that terminates TLS)
         * + sameSite: session.cookie_samesite, else 'Lax' ('None' is sent only with Secure)
         */
        'secure' => null,
        'sameSite' => null,
        /**
         * More session options; null keeps the sessionadmin default:
         * + sessionName: cookie name (default 'SESSION')
         * + rotationChance: % (0-100) of authenticated requests that rotate the id (default 0)
         * + rotationGraceSeconds: seconds a rotated id still forwards to the new one (default 30)
         * + replacedIdTtl: seconds an id replaced by a login/logout stays cookie-less (default 60)
         * + keys: name => value put into $_SESSION when missing
         */
        'sessionName' => null,
        'rotationChance' => null,
        'rotationGraceSeconds' => null,
        'replacedIdTtl' => null,
        'keys' => null,
        /**
         * Session mode of routes that do not set one ('write' or 'readonly').
         * readonly releases the session lock before the controller, so
         * parallel requests of one user do not wait for each other, but what
         * the controller writes to $_SESSION is discarded unless it uses
         * app()->sessionManager->write(fn () => ...). See Route::readOnlySession().
         */
        'default_mode' => 'write',
    ],
    "request" => [
        /**
         * Require the session's CSRF token (X-CSRF-Token, sent by engeen.js from
         * the csrf-token meta tag: Exhaust\Security\Csrf::metaTag()) on every
         * SPA request that is not GET/HEAD/OPTIONS. Print the meta tag in the
         * shell before turning it on. api/raw routes are not affected.
         */
        "csrf" => false,
        /**
         * Your reverse proxies / load balancers (IPs or CIDR). Only behind them
         * is X-Forwarded-For trusted to find the client address.
         */
        "trusted_proxies" => [],
        /**
         * Path prefixes that are an API (e.g. "/api/"): no PHP session is started
         * for them and their errors, 404 and 405 included, are JSON.
         */
        "api_prefixes" => [],
        /**
         * A list of paths that should be ignored by the app. This can be useful
         * when the frontend is requesting resources like assets (favicon, js,
         * css, etc) and you don't want the app to try to manage those requests,
         * but let the server itself manage that request without interfering.
         */
        "ignore" => [
            "assets"
        ],
        /**
         * Fields that are text even when they look like a number or a boolean
         * ("007", "1.10", "TRUE"): the payload keeps the string as sent, at any
         * depth. Exact names or prefixes ending in "*", e.g. ["rut", "code*"].
         */
        "text_fields" => [],
        /**
         * 1.0 compatibility: JSON nulls in the payload become '' (1.1+ keeps
         * null). Temporary, removed in 2.0; logs a deprecation in debug.
         */
        "legacy_null_as_empty_string" => false,
    ],
    /**
     * Maintenance / construction curtains (App::enMantencion(), enConstruccion())
     */
    "maintenance" => [
        /**
         * Seconds sent in Retry-After with the 503, null to omit it.
         */
        "retry_after" => null,
    ],
    /**
     * Access restriction
     */
    "access" => [
        /**
         * Activates or deactivates the validation of
         * connections making requests to the app
         */
        "validate_remote_request_address" => false,
        /**
         * if access->validate_remote_request_address is true,
         * the app will look at this list in order to check if
         * the remote IP is in the whitelist.
         */
        "allowed_remote_request_addresses" => [
            "0.0.0.0",   // allow any incomming request regardless of origin
            // "127.0.0.1",
        ],
    ],
    "websocket" => [
        "library" => "thruway",
        "service_ip" => "0.0.0.0",
        "service_port" => "9090",
        "service_url" => "dev.fw.local", // change it to your needs
        "service_protocol" => "wss",
    ],
    "jwt" => [
        "uses_token" => false,
        "token_type" => "bearer",
        "token_hash" => null,
    ],
    /**
     * Template engine configuration
     *
     * The Exhaust framework comes with a template engine called "Piston"
     * you can check it out by selecting:
     * template_engine->use->piston
     */
    "template_engine" => [
        /**
         * The "Exhaust framework" comes with contracts and facades to seamlessly
         * implement some templating engines. You can chose any of the following
         * ones as they are supported out of the box:
         * + Piston (The template engine packed in this framework)
         * + Twig
         * + Smarty
         * + Blade
         * + Plates
         */
        "use" => "twig",
        "configuration" => [
            "pathToTemplates" => "/resources/templates/",
            "pathToFrameworkTemplates" => "/resources/engeen_templates/",
            "pathToCompilation" => "/storage/templates_compile/",
            "pathToCache" => "/storage/templates_cache/",
            "options" => [
                "debug" => false,
                "strict_variables" => true,
            ],
            "shouldMinifyOutput" => false,
        ],
        "default" => [
            /**
             * Here you can define te default template to load
             */
            "main" => "/landing/landing.html.twig"

        ],
    ],
    /**
     * Database connections
     */
    "DB" => [
        /**
         * Indicate which DB->environment should the system use.
         */
        "use" => "development",
        /**
         * List each environment and its database connection parameters
         */
        "environment" => [
            "development" => [
                "driver" => "mysql",
                "database" => "engine",
                "charset" => "utf8mb4",
                "collation" => "utf8mb4_0900_ai_ci",
                "port" => "3306",
                "host" => "host.docker.internal",
                // "host" => "mysql", // to use it with a docker mysql/mariadb container
                // "host" => "localhost", // to use it with docker mysql/mariadb container in a bundle with the framework
                "user" => "root",
                "password" => "password",
                "root_password" => "password",
            ],
            "production" => [
                "driver" => "mysql",
                "database" => "engine",
                "charset" => "utf8mb4",
                "collation" => "utf8mb4_0900_ai_ci",
                "port" => "3306",
                "host" => "mysql",
                "user" => "root",
                "password" => "password",
                "root_password" => "password",
            ],
        ],
    ],
    /**
     * This section allows you to configure the mailing accounts you
     * want to use in your system.
     */
    "mailing" => [
        "use_mailing" => true,
        "default_account" => "default",
        "accounts" => [
            "default" => [
                "account" => "demo@outlook.com",
                "alias" => "DemoName",
                "password" => "thePasswordHere",
            ],
            "contact" => [
                "account" => "demo@engine.com",
                "alias" => "Contact"
            ],
            "sales" => [
                "account" => "demo@engine.com",
                "alias" => "Contact"
            ],
            "support" => [
                "account" => "demo@engine.com",
                "alias" => "Contact"
            ],
        ],
    ],
    /**
     * The following data is used to configure the website title,
     * main language, description, copyright and other global
     * info displayed in the templates views
     */
    "website" => [
        "app_url" => "dev.engeen.local",
        "app_info" => [
            "language" => "es",
            "title" => "Exhaust app",
            "app_name" => "Exhaust Framework",
            "app_description" => "PHP framework",
            "tag_icon" => "img/engeen.png",
            "copyright_year" => "2026",
            "copyright_text" => "Sebastian Basilio",
        ],
    ],
    /**
     * Here you can define your constants and the Exhaust\App class will load
     * them to the global scope
     */
    "constants" => [
        // "MY_STRING_CONSTANT" => "some value",
        // "MY_BOOL_CONSTANT" => TRUE,
        // "MY_INT_CONSTANT" => 123,
    ],
    /**
     * Headless / API-only mode: no template engine is loaded and every
     * route is dispatched straight to its controller (like ->api() routes).
     */
    "headless" => false,
    /**
     * Built-in liveness (/health) and readiness (/ready) endpoints.
     * They are skipped when the app defines its own route on the same path.
     * Add readiness checks with Exhaust\Health\Health::check('name', fn () => true).
     */
    "health" => [
        "enabled" => true,
        "live_path" => "/health",
        "ready_path" => "/ready",
    ],
];