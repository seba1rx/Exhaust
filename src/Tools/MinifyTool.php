<?php

declare(strict_types=1);

namespace Exhaust\Tools;

/**
 * Light, safe minification of the HTML and JavaScript that exhaust sends (rendered pages when
 * template_engine.configuration.shouldMinifyOutput is on, Commands::script(), dialog html and
 * callbacks).
 *
 * JavaScript is read token by token, so strings, template literals and regular expressions are
 * never changed ('https://…' stays whole). Comments are removed, runs of spaces become one, and
 * line breaks are kept: code that relies on automatic semicolon insertion keeps working.
 * HTML: comments are removed and white space is collapsed, except inside <pre> and <textarea>;
 * inline JavaScript <script> blocks are minified and joined into one block at the end of the
 * body (other script types, such as application/json or module, are left in place untouched).
 */
class MinifyTool
{
    /** Words after which a "/" starts a regular expression, not a division */
    private const REGEX_AFTER_WORDS = [
        'return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw',
        'case', 'do', 'else', 'yield', 'await',
    ];

    /** Characters after which a "/" starts a regular expression, not a division */
    private const REGEX_AFTER_CHARS = '(,=:[!&|?{};+-*%<>~^}';

    /**
     * Minifies JavaScript code: removes comments, collapses spaces and blank lines and drops
     * trailing commas before } and ]. Strings, template literals and regular expressions are
     * copied as they are.
     *
     * @param string $js
     * @return string
     */
    public static function js(string $js): string
    {
        $js = str_replace(["\r\n", "\r"], "\n", $js);
        $len = strlen($js);
        $out = '';
        $i = 0;
        $lastChar = '';      // last significant character written
        $lastWord = '';      // last identifier/number written ('' when the last token was punctuation)
        $space = false;      // white space seen since the last token
        $newline = false;    // line break seen since the last token

        while ($i < $len) {
            $c = $js[$i];
            $next = $js[$i + 1] ?? '';

            if ($c === "\n") {
                $newline = true;
                $i++;
                continue;
            }
            if ($c === ' ' || $c === "\t" || $c === "\f" || $c === "\v") {
                $space = true;
                $i++;
                continue;
            }
            if ($c === '/' && $next === '/') {
                $end = strpos($js, "\n", $i);
                $i = $end === false ? $len : $end;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($js, '*/', $i + 2);
                $stop = $end === false ? $len : $end + 2;
                // a comment with a line break counts as one for semicolon insertion
                if (str_contains(substr($js, $i, $stop - $i), "\n")) {
                    $newline = true;
                } else {
                    $space = true;
                }
                $i = $stop;
                continue;
            }

            // trailing comma before a closing bracket: drop it (only between tokens)
            if (($c === '}' || $c === ']') && $lastChar === ',') {
                $out = rtrim(substr($out, 0, -1));
                $lastChar = substr($out, -1);
            }

            if ($out !== '') {
                if ($newline) {
                    $out .= "\n";
                } elseif ($space) {
                    $out .= ' ';
                }
            }
            $space = $newline = false;

            if ($c === '"' || $c === "'" || $c === '`') {
                $end = $c === '`' ? self::skipTemplate($js, $i) : self::skipQuoted($js, $i, $c);
                $out .= substr($js, $i, $end - $i);
                $i = $end;
                $lastChar = $c;
                $lastWord = '';
                continue;
            }

            if ($c === '/' && self::regexAllowed($lastChar, $lastWord, substr(rtrim($out), -2))) {
                $end = self::skipRegex($js, $i);
                $out .= substr($js, $i, $end - $i);
                $i = $end;
                $lastChar = '/';
                $lastWord = '';
                continue;
            }

            if (self::isWordByte($c)) {
                $start = $i;
                while ($i < $len && self::isWordByte($js[$i])) {
                    $i++;
                }
                $lastWord = substr($js, $start, $i - $start);
                $out .= $lastWord;
                $lastChar = substr($lastWord, -1);
                continue;
            }

            $out .= $c;
            $lastChar = $c;
            $lastWord = '';
            $i++;
        }

        return $out;
    }

    /**
     * Minifies an HTML document or fragment.
     *
     * @param string $html
     * @return string
     */
    public static function html(string $html): string
    {
        $kept = [];
        $keep = static function (string $block) use (&$kept): string {
            $placeholder = "<\x00" . count($kept) . "\x00>"; // tag-shaped: white space around it goes like around a tag
            $kept[$placeholder] = $block;
            return $placeholder;
        };

        // blocks whose white space matters
        $html = (string) preg_replace_callback(
            '/<(pre|textarea)\b[^>]*>.*?<\/\1>/is',
            static fn (array $m): string => $keep($m[0]),
            $html
        );

        // comments and scripts in one pass, in document order: a script inside a comment is
        // removed with it, and a comment-like string inside a script stays in the script.
        // Inline JavaScript is minified and moved to one block; other script types stay as they are
        $scripts = [];
        $html = (string) preg_replace_callback(
            '/<!--[\s\S]*?-->|<script\b([^>]*)>(.*?)<\/script>/is',
            static function (array $m) use (&$scripts, $keep): string {
                if (str_starts_with($m[0], '<!--')) {
                    return '';
                }
                $attributes = $m[1];
                if (preg_match('/\bsrc\s*=/i', $attributes)) {
                    return $m[0];
                }
                if (preg_match('/\btype\s*=\s*["\']?([^"\'\s>]+)/i', $attributes, $type)
                    && !in_array(strtolower($type[1]), ['text/javascript', 'application/javascript'], true)) {
                    return $keep($m[0]);
                }
                $scripts[] = trim(self::js($m[2]));
                return '';
            },
            $html
        );

        $html = (string) preg_replace(
            ['/\s+/', '/>\s+</', '/(["\'])\s+>/', '/=\s+(["\'])/'],
            [' ', '><', '$1>', '=$1'],
            $html
        );
        $html = strtr($html, $kept);

        $scripts = array_values(array_filter($scripts, static fn (string $s): bool => $s !== ''));
        if ($scripts !== []) {
            $block = '<script>' . implode(";\n", $scripts) . '</script>';
            $pos = strripos($html, '</body>');
            $html = $pos === false ? $html . $block : substr_replace($html, $block, $pos, 0);
        }

        return $html;
    }

    /**
     * Same as html() (kept for callers of the 1.x API).
     *
     * @param string $content
     * @return string
     */
    public static function minify(string $content): string
    {
        return self::html($content);
    }

    /**
     * Finds the end of a string or template literal.
     *
     * @param string $js
     * @param int $start position of the opening quote
     * @param string $quote ', " or `
     * @return int position after the closing quote (or the end of the code)
     */
    private static function skipQuoted(string $js, int $start, string $quote): int
    {
        $len = strlen($js);
        for ($i = $start + 1; $i < $len; $i++) {
            if ($js[$i] === '\\') {
                $i++;
                continue;
            }
            if ($js[$i] === $quote) {
                return $i + 1;
            }
        }
        return $len;
    }

    /**
     * Finds the end of a template literal, following the ${...} expressions in it (which may
     * hold strings and template literals of their own).
     *
     * @param string $js
     * @param int $start position of the opening backtick
     * @return int position after the closing backtick (or the end of the code)
     */
    private static function skipTemplate(string $js, int $start): int
    {
        $len = strlen($js);
        for ($i = $start + 1; $i < $len; $i++) {
            $c = $js[$i];
            if ($c === '\\') {
                $i++;
            } elseif ($c === '`') {
                return $i + 1;
            } elseif ($c === '$' && ($js[$i + 1] ?? '') === '{') {
                $i = self::skipTemplateExpression($js, $i + 2) - 1;
            }
        }
        return $len;
    }

    /**
     * Finds the end of a ${...} expression of a template literal.
     *
     * @param string $js
     * @param int $start position after "${"
     * @return int position after the closing brace (or the end of the code)
     */
    private static function skipTemplateExpression(string $js, int $start): int
    {
        $len = strlen($js);
        $depth = 1;
        $i = $start;
        while ($i < $len) {
            $c = $js[$i];
            if ($c === '"' || $c === "'") {
                $i = self::skipQuoted($js, $i, $c);
                continue;
            }
            if ($c === '`') {
                $i = self::skipTemplate($js, $i);
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}' && --$depth === 0) {
                return $i + 1;
            }
            $i++;
        }
        return $len;
    }

    /**
     * Finds the end of a regular expression literal (its flags are read as a word afterwards).
     *
     * @param string $js
     * @param int $start position of the opening slash
     * @return int position after the closing slash (or the end of the line)
     */
    private static function skipRegex(string $js, int $start): int
    {
        $len = strlen($js);
        $inClass = false;
        for ($i = $start + 1; $i < $len; $i++) {
            $c = $js[$i];
            if ($c === '\\') {
                $i++;
            } elseif ($c === "\n") {
                return $i;
            } elseif ($c === '[') {
                $inClass = true;
            } elseif ($c === ']') {
                $inClass = false;
            } elseif ($c === '/' && !$inClass) {
                return $i + 1;
            }
        }
        return $len;
    }

    /**
     * Whether a "/" after the previous token starts a regular expression.
     *
     * @param string $lastChar last significant character written
     * @param string $lastWord last word written, '' after punctuation
     * @param string $tail last two characters written ("++" or "--" end an operand: a / after them divides)
     * @return bool
     */
    private static function regexAllowed(string $lastChar, string $lastWord, string $tail = ''): bool
    {
        if ($lastWord !== '') {
            return in_array($lastWord, self::REGEX_AFTER_WORDS, true);
        }
        if ($tail === '++' || $tail === '--') {
            return false;
        }
        return $lastChar === '' || str_contains(self::REGEX_AFTER_CHARS, $lastChar);
    }

    /**
     * Whether a byte belongs to an identifier or a number (UTF-8 bytes included).
     *
     * @param string $c one byte
     * @return bool
     */
    private static function isWordByte(string $c): bool
    {
        return ctype_alnum($c) || $c === '_' || $c === '$' || ord($c) >= 0x80;
    }
}
