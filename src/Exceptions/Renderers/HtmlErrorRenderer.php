<?php

declare(strict_types=1);

namespace Exhaust\Exceptions\Renderers;

use Exhaust\Contracts\ErrorRendererBlueprint;
use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\HttpError;
use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Support\Paths;

/**
 * HTML error page ("curtain") of the consuming app, for browser navigation.
 *
 * Looks in resources/html_curtains/ (then the old misspelled
 * resources/html_courtains/) for {status}.html, then 4xx.html / 5xx.html,
 * then 500.html, which answers any status as in 1.1 (add 404.html or
 * 4xx.html for client errors; the curtain can read $status). Without
 * curtains the body is a minimal <h1>404 Not Found</h1>.
 *
 * The curtain is a PHP file run with the 1.1 variables in scope: $t (the
 * Throwable, or an HttpException for a bare status), $conf, $request,
 * $debug, plus $status, $message (client-safe) and $requestId.
 */
final class HtmlErrorRenderer implements ErrorRendererBlueprint
{
    /** Curtain directories, newest name first */
    private const DIRECTORIES = ['resources/html_curtains', 'resources/html_courtains'];

    /**
     * @param ErrorOptions $options source of $debug for the curtain
     */
    public function __construct(private readonly ErrorOptions $options = new ErrorOptions())
    {
    }

    /**
     * {@inheritDoc}
     */
    public function render(HttpError $error, Request $request): Response
    {
        $curtain = self::findCurtain($error->status);
        $html = $curtain === null ? self::minimal($error->status) : $this->runCurtain($curtain, $error, $request);

        return Response::html($html, $error->status)->withHeaders($error->headers);
    }

    /**
     * Builds the page used when the app has no curtain.
     *
     * @param int $status
     * @return string e.g. <h1>404 Not Found</h1>
     */
    public static function minimal(int $status): string
    {
        return '<h1>' . $status . ' ' . htmlspecialchars(HttpException::reason($status)) . '</h1>';
    }

    /**
     * Finds the curtain file for a status.
     *
     * @param int $status
     * @return string|null absolute path, null when the app has none
     */
    private static function findCurtain(int $status): ?string
    {
        $names = array_unique([$status . '.html', intdiv($status, 100) . 'xx.html', '500.html']);

        foreach (self::DIRECTORIES as $dir) {
            foreach ($names as $name) {
                $file = Paths::base($dir . '/' . $name);
                if (is_file($file)) {
                    return $file;
                }
            }
        }
        return null;
    }

    /**
     * Runs a curtain and captures its output.
     *
     * @param string $file
     * @param HttpError $error
     * @param Request $request
     * @return string the HTML
     * @throws \Throwable whatever the curtain throws (its buffer is discarded)
     */
    private function runCurtain(string $file, HttpError $error, Request $request): string
    {
        $t = $error->exception ?? new HttpException($error->status, $error->message, $error->headers);
        $conf = config();

        ob_start();
        try {
            // the parameters are the variables the curtain sees, named as in 1.1
            (static function (string $__file, \Throwable $t, ?object $conf, Request $request, bool $debug, int $status, string $message, string $requestId): void {
                require $__file;
            })($file, $t, is_object($conf) ? $conf : null, $request, $this->options->debug, $error->status, $error->message, $error->requestId);
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}
