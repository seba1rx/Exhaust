<?php

declare(strict_types=1);

namespace tests\Exhaust\Tools;

use Exhaust\Tools\MinifyTool;
use PHPUnit\Framework\TestCase;

final class MinifyToolTest extends TestCase
{
    // --- html() / minify() ---

    public function test_html_removes_newlines(): void
    {
        $html = "<div>\n    <p>Hello</p>\n</div>";
        $result = MinifyTool::html($html);
        $this->assertStringNotContainsString("\n", $result);
    }

    public function test_html_removes_extra_whitespace_between_tags(): void
    {
        $html = "<div>   <p>text</p>   </div>";
        $result = MinifyTool::html($html);
        $this->assertStringContainsString('<div><p>', $result);
    }

    public function test_html_removes_html_comments(): void
    {
        $html = "<div><!-- this is a comment --><p>text</p></div>";
        $result = MinifyTool::html($html);
        $this->assertStringNotContainsString('<!--', $result);
        $this->assertStringNotContainsString('-->', $result);
        $this->assertStringContainsString('<p>text</p>', $result);
    }

    public function test_html_keeps_the_white_space_of_pre_and_textarea(): void
    {
        $html = "<div>\n  <pre class=\"x\">  keep\n    this</pre>\n  <textarea>a\n  b</textarea>\n  <p>  x  </p></div>";

        $this->assertSame("<div><pre class=\"x\">  keep\n    this</pre><textarea>a\n  b</textarea><p> x </p></div>", MinifyTool::html($html));
    }

    public function test_html_keeps_the_code_after_a_line_comment_in_a_script(): void
    {
        $html = "<html><body><p>x</p>\n<script>\nvar a = 1; // note\nvar b = 'https://x.test/a';\n</script>\n</body></html>";

        $this->assertSame("<html><body><p>x</p><script>var a = 1;\nvar b = 'https://x.test/a';</script></body></html>", MinifyTool::html($html));
    }

    public function test_html_leaves_non_javascript_scripts_in_place(): void
    {
        $html = "<body><script type=\"application/json\">{\n  \"a\": \"//b\"\n}</script><script>go()</script></body>";

        $this->assertSame("<body><script type=\"application/json\">{\n  \"a\": \"//b\"\n}</script><script>go()</script></body>", MinifyTool::html($html));
    }

    public function test_html_merges_multiple_script_tags(): void
    {
        $html = "<html><body><script>var a = 1;</script><script>var b = 2;</script></body></html>";
        $result = MinifyTool::html($html);
        // Multiple inline scripts are merged into one
        $scriptCount = substr_count($result, '<script>');
        $this->assertEquals(1, $scriptCount);
    }

    public function test_html_does_not_touch_script_with_src(): void
    {
        $html = '<html><body><script src="app.js"></script></body></html>';
        $result = MinifyTool::html($html);
        $this->assertStringContainsString('src="app.js"', $result);
    }

    // --- js() ---

    public function test_js_removes_single_line_comments(): void
    {
        $js = "var a = 1; // this is a comment\nvar b = 2;";
        $result = MinifyTool::js($js);
        $this->assertStringNotContainsString('//', $result);
    }

    public function test_js_removes_block_comments(): void
    {
        $js = "/* block comment */\nvar a = 1;";
        $result = MinifyTool::js($js);
        $this->assertStringNotContainsString('/*', $result);
        $this->assertStringContainsString('var a = 1;', $result);
    }

    public function test_js_removes_trailing_commas_before_closing_brace(): void
    {
        $js = 'var obj = {"key": "value",}';
        $result = MinifyTool::js($js);
        $this->assertStringNotContainsString(',}', $result);
    }

    public function test_js_never_changes_strings_template_literals_or_regexes(): void
    {
        $js = "var u = 'https://x.test/a'; // note\nvar t = `a  //  b\n  c`;\nvar r = /\\/\\/[a/]+/g.test(u);\nvar d = 10 / 2 / 1;";

        $this->assertSame("var u = 'https://x.test/a';\nvar t = `a  //  b\n  c`;\nvar r = /\\/\\/[a/]+/g.test(u);\nvar d = 10 / 2 / 1;", MinifyTool::js($js));
    }

    public function test_js_keeps_line_breaks_for_automatic_semicolons(): void
    {
        $js = "let a = 1\n\n    let b = a\n    /* block\n       comment */ b++\n    return b";

        $this->assertSame("let a = 1\nlet b = a\nb++\nreturn b", MinifyTool::js($js));
    }

    public function test_js_keeps_a_comma_inside_a_string(): void
    {
        $this->assertSame("f('a, }', [1, 2])", MinifyTool::js("f('a, }', [1, 2,])"));
    }

    public function test_js_follows_nested_template_literals(): void
    {
        $js = "const s = `\${xs.map(i => `<b>don't</b>`).join('')}`;\nconst u = 'https://a.b';";

        $this->assertSame($js, MinifyTool::js($js));
    }

    public function test_js_reads_a_slash_after_increment_as_division(): void
    {
        $js = "x = i++ / 2; s = \"a/b // c\";\ny = j-- / 2; t = '//';";

        $this->assertSame($js, MinifyTool::js($js));
    }

    public function test_html_a_commented_out_script_stays_out(): void
    {
        $html = "<body><!-- <script>alert(1)</script> --><p>x</p><script>go()</script></body>";

        $this->assertSame('<body><p>x</p><script>go()</script></body>', MinifyTool::html($html));
    }

    // --- minify() ---

    public function test_minify_collapses_tabs_to_single_space(): void
    {
        $content = "a\t\t\tb";
        $result = MinifyTool::minify($content);
        $this->assertStringNotContainsString("\t", $result);
    }

    public function test_minify_empty_string_returns_empty(): void
    {
        $result = MinifyTool::minify('');
        $this->assertEquals('', $result);
    }

    public function test_minify_strips_space_after_equals_before_quote(): void
    {
        $html = '<div class= "foo"></div>';
        $result = MinifyTool::minify($html);
        $this->assertStringContainsString('class="foo"', $result);
    }
}
