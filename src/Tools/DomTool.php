<?php

declare(strict_types=1);

namespace Exhaust\Tools;

use DOMWrap\Document;

/**
 * Small HTML edits on top of DOMWrap\Document: each method takes an HTML string,
 * applies one change and returns the resulting HTML.
 *
 * A fragment in gives a fragment out ('<ul>...</ul>'); a whole document in
 * (with <html> or a doctype) gives the whole document out. Every call parses
 * its own input: nothing is carried over from a previous call.
 *
 * @see https://github.com/scotteh/php-dom-wrapper
 */
class DomTool
{
    /**
     * Document of the last call (init(), reset() or any edit).
     *
     * @var Document|null
     */
    private static ?Document $dom = null;

    /**
     * Whether the last input was a whole document rather than a fragment.
     *
     * @var bool
     */
    private static bool $isDocument = false;

    /**
     * Parses $input into a new document.
     *
     * @param string $input HTML fragment or document
     * @return void loads the document that getHtml() returns
     */
    public static function init(string $input): void
    {
        self::$isDocument = (bool) preg_match('/<!doctype|<html[\s>]/i', $input);
        self::$dom = new Document();
        self::$dom->html($input);
    }

    /**
     * Same as init(), kept for code written against the 1.x API.
     *
     * @param string $input HTML fragment or document
     * @return void loads the document that getHtml() returns
     */
    public static function reset(string $input): void
    {
        self::init($input);
    }

    /**
     * Forgets the document of the last call.
     *
     * @return void getHtml() returns '' afterwards
     */
    public static function clear(): void
    {
        self::$dom = null;
        self::$isDocument = false;
    }

    /**
     * Returns the HTML of the document of the last call.
     *
     * @return string fragment or whole document, as the input was ('' before any call)
     */
    public static function getHtml(): string
    {
        if (self::$dom === null) {
            return '';
        }

        return self::$isDocument
            ? trim((string) self::$dom->html())
            : (string) self::$dom->find('body')->html();
    }

    /**
     * Appends $append inside every element matching $selector.
     *
     * @param string $input HTML fragment or document
     * @param string $selector CSS selector
     * @param string $append HTML to insert as last child
     * @return string the resulting HTML
     */
    public static function append(string $input, string $selector, string $append): string
    {
        self::init($input);
        self::$dom->find($selector)->appendWith($append);
        return self::getHtml();
    }

    /**
     * Prepends $prepend inside every element matching $selector.
     *
     * @param string $input HTML fragment or document
     * @param string $selector CSS selector
     * @param string $prepend HTML to insert as first child
     * @return string the resulting HTML
     */
    public static function prepend(string $input, string $selector, string $prepend): string
    {
        self::init($input);
        self::$dom->find($selector)->prependWith($prepend);
        return self::getHtml();
    }

    /**
     * Sets an attribute on the elements matching $selector.
     *
     * @param string $input HTML fragment or document
     * @param string $attribute attribute name
     * @param string $value attribute value (escaped on output)
     * @param string $selector CSS selector; by default the top-level elements of a fragment
     * @return string the resulting HTML
     */
    public static function setAttribute(string $input, string $attribute, string $value, string $selector = 'body > *'): string
    {
        self::init($input);
        self::$dom->find($selector)->attr($attribute, $value);
        return self::getHtml();
    }

    /**
     * Removes the elements matching $selector.
     *
     * @param string $input HTML fragment or document
     * @param string $selector CSS selector
     * @return string the resulting HTML
     */
    public static function destroy(string $input, string $selector): string
    {
        self::init($input);
        self::$dom->find($selector)->destroy();
        return self::getHtml();
    }

    /**
     * Removes a class from the elements matching $selector.
     *
     * @param string $input HTML fragment or document
     * @param string $selector CSS selector
     * @param string $class class name
     * @return string the resulting HTML
     */
    public static function removeClass(string $input, string $selector, string $class): string
    {
        self::init($input);
        self::$dom->find($selector)->removeClass($class);
        return self::getHtml();
    }

    /**
     * Tells whether any element matching $selector has $class.
     *
     * @param string $input HTML fragment or document
     * @param string $selector CSS selector
     * @param string $class class name
     * @return bool
     */
    public static function hasClass(string $input, string $selector, string $class): bool
    {
        self::init($input);
        return (bool) self::$dom->find($selector)->hasClass($class);
    }
}
