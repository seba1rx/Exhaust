<?php

declare(strict_types=1);

namespace Exhaust\Exceptions;

/**
 * Stack trace for logs without the arguments of the frames.
 *
 * Throwable::getTraceAsString() prints them (unless zend.exception_ignore_args is on), so a
 * password or a token passed to any function on the way ends up in the log.
 */
final class Trace
{
    /**
     * Formats the trace as getTraceAsString() does, with empty parentheses.
     *
     * @param \Throwable $e
     * @return string one line per frame
     */
    public static function of(\Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $frame) {
            $where = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
            $lines[] = '#' . count($lines) . " {$where}: " . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
        }
        $lines[] = '#' . count($lines) . ' {main}';
        return implode("\n", $lines);
    }
}
