<?php

declare(strict_types=1);

namespace tests\Exhaust\Tools;

use Exhaust\Tools\DomTool;
use PHPUnit\Framework\TestCase;

final class DomToolTest extends TestCase
{
    protected function tearDown(): void
    {
        DomTool::clear();
    }

    public function test_append_returns_the_fragment_with_the_new_child(): void
    {
        $this->assertSame(
            '<ul class="a"><li>a</li><li>b</li></ul>',
            DomTool::append('<ul class="a"><li>a</li></ul>', 'ul', '<li>b</li>'),
        );
    }

    public function test_prepend_returns_the_fragment_with_the_new_first_child(): void
    {
        $this->assertSame('<ul><li>0</li><li>a</li></ul>', DomTool::prepend('<ul><li>a</li></ul>', 'ul', '<li>0</li>'));
    }

    public function test_setAttribute_on_top_level_elements_by_default_and_escaped(): void
    {
        $this->assertSame(
            '<div id="x" data-a=\'1"&gt;\'>hi</div><p data-a=\'1"&gt;\'>2</p>',
            DomTool::setAttribute('<div id="x">hi</div><p>2</p>', 'data-a', '1">'),
        );
    }

    public function test_setAttribute_with_a_selector(): void
    {
        $this->assertSame(
            '<div><a href="/x">x</a></div>',
            DomTool::setAttribute('<div><a>x</a></div>', 'href', '/x', 'a'),
        );
    }

    public function test_destroy_removes_matching_elements(): void
    {
        $this->assertSame('<div><p>keep</p></div>', DomTool::destroy('<div><p>keep</p><script>x()</script></div>', 'script'));
    }

    public function test_removeClass_and_hasClass(): void
    {
        $html = '<p class="a b">x</p>';
        $this->assertTrue(DomTool::hasClass($html, 'p', 'a'));
        $this->assertFalse(DomTool::hasClass($html, 'p', 'c'));
        $this->assertSame('<p class="b">x</p>', DomTool::removeClass($html, 'p', 'a'));
    }

    public function test_calls_do_not_leak_into_each_other(): void
    {
        DomTool::append('<ul><li>a</li></ul>', 'ul', '<li>b</li>');
        $this->assertSame('<p>only</p>', DomTool::destroy('<p>only</p>', 'ul'));
    }

    public function test_a_whole_document_stays_a_whole_document(): void
    {
        $out = DomTool::append('<!DOCTYPE html><html><head><title>t</title></head><body><main></main></body></html>', 'main', '<p>x</p>');

        $this->assertStringStartsWith('<!DOCTYPE html>', $out);
        $this->assertStringContainsString('<title>t</title>', $out);
        $this->assertStringContainsString('<main><p>x</p></main>', $out);
    }

    public function test_utf8_text_survives(): void
    {
        $this->assertSame('<p>á ñ &amp; <b>x</b></p>', DomTool::removeClass('<p>á ñ &amp; <b>x</b></p>', 'b', 'none'));
    }

    public function test_init_reset_and_getHtml(): void
    {
        DomTool::init('<p>1</p>');
        $this->assertSame('<p>1</p>', DomTool::getHtml());
        DomTool::reset('<p>2</p>');
        $this->assertSame('<p>2</p>', DomTool::getHtml());
        DomTool::clear();
        $this->assertSame('', DomTool::getHtml());
    }
}
