<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * How much of an error the client sees, and the texts of the error dialog.
 *
 *   ErrorOptions::fromConfig(app()->conf);
 *   new ErrorOptions(debug: true);           // tests
 *
 * Dialog texts accept the placeholders {status}, {reason} and {message}.
 */
final readonly class ErrorOptions
{
    /** Dialog text of server errors whose message is hidden */
    public const GENERIC_DIALOG_TEXT = 'Contact the system manager or try again';

    /**
     * @param bool $debug debug.backend: show messages of unexpected errors and the exception class/file/line
     * @param bool $showDetail exception.show_detail: show messages of unexpected errors to SPA users (dialog/HTML only)
     * @param bool $showTrace exception.show_trace: add the stack trace to debug output and to the error log
     * @param bool $headless config "headless": every answer is JSON
     * @param string $dialogTitle exception.dialog.title
     * @param string|null $dialogText exception.dialog.text; null = '{message}', or GENERIC_DIALOG_TEXT for a hidden 5xx message
     */
    public function __construct(
        public bool $debug = false,
        public bool $showDetail = false,
        public bool $showTrace = false,
        public bool $headless = false,
        public string $dialogTitle = '{reason}',
        public ?string $dialogText = null,
    ) {
    }

    /**
     * Reads the options from the app configuration.
     *
     * @param object|null $conf app()->conf; null (app not bootstrapped) gives the defaults
     * @return self
     */
    public static function fromConfig(?object $conf): self
    {
        $dialog = $conf->exception->dialog ?? null;
        $text = $dialog->text ?? null;

        return new self(
            debug: (bool) ($conf->debug->backend ?? false),
            showDetail: (bool) ($conf->exception->show_detail ?? false),
            showTrace: (bool) ($conf->exception->show_trace ?? false),
            headless: (bool) ($conf->headless ?? false),
            dialogTitle: (string) ($dialog->title ?? '{reason}'),
            dialogText: $text === null ? null : (string) $text,
        );
    }
}
