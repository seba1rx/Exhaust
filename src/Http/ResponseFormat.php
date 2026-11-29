<?php

declare(strict_types=1);

namespace Exhaust\Http;

/**
 * Body formats the framework answers with (chosen by ContentNegotiator).
 */
enum ResponseFormat: string
{
    /** {"error", "code", "request_id"} bodies for api routes and JSON clients */
    case Json = 'json';

    /** "404 Not Found" plain text for raw routes and clients like curl */
    case Text = 'text';

    /** Engeen commands (log + dialog) for async SPA requests */
    case Commands = 'commands';

    /** HTML pages (curtains) for browser navigation */
    case Html = 'html';
}
