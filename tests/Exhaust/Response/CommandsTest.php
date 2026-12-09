<?php

declare(strict_types=1);

namespace tests\Exhaust\Response;

use Exhaust\Response\Commands;
use Exhaust\Exceptions\LogicException;
use PHPUnit\Framework\TestCase;

final class CommandsTest extends TestCase
{
    protected function setUp(): void
    {
        // Reset static $commands between tests via reflection
        $prop = new \ReflectionProperty(Commands::class, 'commands');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
    }

    // --- echo ---

    public function test_echo_stores_html(): void
    {
        Commands::echo('<div>Hello</div>');
        $this->assertEquals('<div>Hello</div>', Commands::all()['echo']);
    }

    // --- html ---

    public function test_html_stores_content_by_node_id(): void
    {
        Commands::html('main-content', '<p>Body</p>');
        $cmds = Commands::all();
        $this->assertArrayHasKey('html', $cmds);
        $this->assertEquals('<p>Body</p>', $cmds['html']['main-content']);
    }

    public function test_html_accumulates_multiple_nodes(): void
    {
        Commands::html('header', '<h1>Title</h1>');
        Commands::html('footer', '<footer>End</footer>');
        $cmds = Commands::all();
        $this->assertCount(2, $cmds['html']);
    }

    // --- assignValue ---

    public function test_assignValue_stores_variable(): void
    {
        Commands::assignValue('myVar', 42);
        $cmds = Commands::all();
        $this->assertArrayHasKey('assignValue', $cmds);
        $this->assertEquals(42, $cmds['assignValue']['myVar']);
    }

    public function test_assignValue_keeps_every_assignment_of_the_response(): void
    {
        Commands::assignValue('first', 1);
        Commands::assignValue('second', 'two');
        $this->assertSame(['first' => 1, 'second' => 'two'], Commands::all()['assignValue']);
    }

    public function test_assignValue_assigning_the_same_name_twice_keeps_the_last(): void
    {
        Commands::assignValue('v', 1);
        Commands::assignValue('v', 2);
        $this->assertSame(['v' => 2], Commands::all()['assignValue']);
    }

    // --- console_log ---

    public function test_console_log_stores_value(): void
    {
        Commands::console_log('debug info');
        $this->assertEquals('debug info', Commands::all()['console_log']);
    }

    // --- log ---

    public function test_log_stores_typed_entry(): void
    {
        Commands::log('info', 'Something happened');
        $cmds = Commands::all();
        $this->assertArrayHasKey('log', $cmds);
        $this->assertEquals('Something happened', $cmds['log']['info']['text']);
    }

    public function test_log_with_details(): void
    {
        Commands::log('error', 'Failed', ['code' => 500]);
        $cmds = Commands::all();
        $this->assertEquals(['code' => 500], $cmds['log']['error']['details']);
    }

    // --- dialog ---

    public function test_dialog_stores_typed_dialog(): void
    {
        Commands::dialog('success', ['title' => 'Done', 'text' => 'All good']);
        $cmds = Commands::all();
        $this->assertArrayHasKey('dialog', $cmds);
        $this->assertEquals('Done', $cmds['dialog']['success']['title']);
    }

    // --- script ---

    public function test_toast_stores_typed_toast_that_validates(): void
    {
        Commands::toast('success', ['title' => 'Saved', 'duration' => 3000, 'position' => 'top-end']);
        Commands::toast('error', ['title' => 'Failed']);

        $cmds = Commands::all();
        $this->assertSame(['title' => 'Saved', 'duration' => 3000, 'position' => 'top-end'], $cmds['toast']['success']);
        $this->assertSame(['title' => 'Failed'], $cmds['toast']['error']);
        $this->assertSame($cmds, Commands::validateCommands($cmds));
    }

    public function test_toast_with_an_unknown_type_fails_validation(): void
    {
        Commands::toast('loud', ['title' => 'x']);

        $this->expectException(\Exception::class);
        Commands::validateCommands(Commands::all());
    }

    public function test_script_stores_minified_js(): void
    {
        Commands::script('var x = 1;');
        $this->assertArrayHasKey('script', Commands::all());
    }

    public function test_script_accumulates_as_one_string(): void
    {
        Commands::script('a()');
        Commands::script('b()');

        $this->assertSame("a();\nb()", Commands::all()['script']);
        $this->assertSame(Commands::all(), Commands::validateCommands(Commands::all()));
    }

    public function test_script_replace_drops_previous_scripts(): void
    {
        Commands::script('a()');
        Commands::script('b()', replace: true);

        $this->assertSame('b()', Commands::all()['script']);
    }

    public function test_script_ignores_blank_pieces(): void
    {
        Commands::script('   ');
        $this->assertArrayNotHasKey('script', Commands::all());

        Commands::script('a()');
        Commands::script("\n  ");
        $this->assertSame('a()', Commands::all()['script']);
    }

    public function test_script_keeps_iifes_apart(): void
    {
        Commands::script('(function(){ one(); })()');
        Commands::script('(function(){ two(); })()');

        $this->assertStringContainsString("})();\n(function", Commands::all()['script']);
    }

    // --- reset / toResponse ---

    public function test_reset_drops_every_command(): void
    {
        Commands::html('main', '<p>x</p>');
        Commands::reset();

        $this->assertSame([], Commands::all());
    }

    public function test_to_response_validates_and_wraps_in_json(): void
    {
        Commands::dialog('error', ['title' => 'Check the form']);
        $response = Commands::toResponse(422);

        $this->assertSame(422, $response->getStatus());
        $this->assertSame(['dialog' => ['error' => ['title' => 'Check the form']]], $response->getJson());
        $this->assertSame('application/json; charset=utf-8', $response->getHeader('Content-Type'));
    }

    public function test_to_response_rejects_invalid_commands(): void
    {
        Commands::dialog('nope', ['title' => 'x']);

        $this->expectException(\Exception::class);
        Commands::toResponse();
    }

    // --- apiResponse ---

    public function test_apiResponse_stores_object(): void
    {
        Commands::apiResponse(['status' => 'ok', 'count' => 3]);
        $cmds = Commands::all();
        $this->assertArrayHasKey('api', $cmds);
        $this->assertEquals('ok', $cmds['api']->status);
    }

    // --- all / getCommands ---

    public function test_all_and_getCommands_return_same_data(): void
    {
        Commands::echo('test');
        $this->assertEquals(Commands::all(), Commands::getCommands());
    }

    // --- validateCommands ---

    public function test_validateCommands_accepts_valid_echo(): void
    {
        $data = ['echo' => '<html></html>'];
        $result = Commands::validateCommands($data);
        $this->assertEquals($data, $result);
    }

    public function test_validateCommands_accepts_valid_html(): void
    {
        $data = ['html' => ['node' => '<p>content</p>']];
        $result = Commands::validateCommands($data);
        $this->assertEquals($data, $result);
    }

    public function test_validateCommands_accepts_valid_log(): void
    {
        $data = ['log' => ['info' => ['text' => 'msg']]];
        $result = Commands::validateCommands($data);
        $this->assertEquals($data, $result);
    }

    public function test_validateCommands_accepts_valid_dialog(): void
    {
        $data = ['dialog' => ['success' => ['title' => 'Ok', 'text' => 'Done']]];
        $result = Commands::validateCommands($data);
        $this->assertEquals($data, $result);
    }

    public function test_validateCommands_throws_on_unknown_command(): void
    {
        $this->expectException(\LogicException::class);
        Commands::validateCommands(['unknownCmd' => 'value']);
    }

    public function test_validateCommands_throws_on_empty_echo(): void
    {
        $this->expectException(\Exception::class);
        Commands::validateCommands(['echo' => '']);
    }

    public function test_validateCommands_throws_on_empty_html_array(): void
    {
        $this->expectException(\Exception::class);
        Commands::validateCommands(['html' => []]);
    }

    public function test_validateCommands_throws_on_invalid_log_type(): void
    {
        $this->expectException(\Exception::class);
        Commands::validateCommands(['log' => ['invalid_type' => ['text' => 'msg']]]);
    }

    public function test_validateCommands_throws_on_invalid_dialog_type(): void
    {
        $this->expectException(\Exception::class);
        Commands::validateCommands(['dialog' => ['invalid' => ['title' => 'T', 'text' => 'B']]]);
    }

    // --- dialogBuilder ---

    public function test_dialogBuilder_builds_basic_dialog(): void
    {
        $dialog = Commands::dialogBuilder('success', 'Title', 'Body text');
        $this->assertEquals('success', $dialog['icon']);
        $this->assertEquals('Title', $dialog['title']);
        $this->assertEquals('Body text', $dialog['text']);
    }

    public function test_dialogBuilder_with_confirm_button(): void
    {
        $dialog = Commands::dialogBuilder(
            icon: 'info',
            title: 'Confirm?',
            btn_confirm: ['text' => 'Yes']
        );
        $this->assertEquals('Yes', $dialog['buttons']['confirm']['text']);
    }

    public function test_dialogBuilder_confirm_button_throws_without_text(): void
    {
        $this->expectException(LogicException::class);
        Commands::dialogBuilder(
            icon: 'info',
            btn_confirm: ['class' => 'btn-primary']
        );
    }

    public function test_dialogBuilder_with_timer(): void
    {
        $dialog = Commands::dialogBuilder(
            icon: 'success',
            title: 'Auto close',
            timer: ['time' => 3000]
        );
        $this->assertArrayHasKey('timer', $dialog);
    }

    public function test_dialogBuilder_show_loading(): void
    {
        $dialog = Commands::dialogBuilder(icon: 'info', showLoading: true);
        $this->assertTrue($dialog['showLoading']);
    }

    // --- includeScript / includeCss ---

    public function test_include_script_queues_urls_in_order_without_duplicates(): void
    {
        Commands::includeScript('/assets/js/a.js');
        Commands::includeScript(['/assets/js/b.js', '/assets/js/a.js', ' /vendor/a.js ']);

        $this->assertSame(['/assets/js/a.js', '/assets/js/b.js', '/vendor/a.js'], Commands::all()['includeScript']);
    }

    public function test_same_file_name_in_different_directories_is_kept(): void
    {
        Commands::includeCss(['/a/app.css', '/b/app.css']);

        $this->assertSame(['/a/app.css', '/b/app.css'], Commands::all()['includeCss']);
    }

    public function test_include_commands_pass_validation_and_encode_as_lists(): void
    {
        Commands::includeScript('/a.js');
        Commands::includeCss('/a.css');
        Commands::script('useA()');

        $this->assertSame(Commands::all(), Commands::validateCommands(Commands::all()));
        $this->assertSame(['/a.js'], Commands::toResponse()->getJson()['includeScript']);
    }

    public function test_include_rejects_empty_urls(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Commands::includeScript(['/a.js', '  ']);
    }

    public function test_validation_rejects_malformed_include_commands(): void
    {
        foreach ([[], ['k' => '/a.js'], [''], [5], '/a.js'] as $bad) {
            try {
                Commands::validateCommands(['includeScript' => $bad]);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\Exception $e) {
                $this->assertStringContainsString('includescript', $e->getMessage());
            }
        }
    }

    // --- 1.3: empty html, clear(), timer callback ---

    public function test_html_accepts_empty_content_and_clear_empties(): void
    {
        Commands::html("a", "");
        Commands::clear("b");
        $this->assertSame(["a" => "", "b" => ""], Commands::all()["html"]);
        $this->assertSame(Commands::all(), Commands::validateCommands(Commands::all()));
    }

    public function test_validate_rejects_non_string_html(): void
    {
        $this->expectException(\Exception::class);
        Commands::validateCommands(["html" => ["a" => ["x"]]]);
    }

    public function test_dialog_with_timer_callback_validates(): void
    {
        $dialog = Commands::dialogBuilder(icon: "info", title: "T", timer: ["time" => 2000, "callback" => "go()"]);
        Commands::dialog(type: "info", options: $dialog);
        $this->assertSame(Commands::all(), Commands::validateCommands(Commands::all()));
    }
}
