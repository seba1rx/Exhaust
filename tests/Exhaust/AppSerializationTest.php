<?php

declare(strict_types=1);

namespace tests\Exhaust;

use Exhaust\App;
use PHPUnit\Framework\TestCase;

/**
 * A view that dumps app() (json_encode, var_dump, print_r) must not print the configuration:
 * it holds the database and mail passwords.
 */
final class AppSerializationTest extends TestCase
{
    private App $app;
    private ?object $previousConf;

    protected function setUp(): void
    {
        $this->app = App::getInstance();
        $this->previousConf = $this->app->conf ?? null;
        $this->app->conf = (object) ['DB' => (object) ['environment' => (object) ['main' => (object) ['password' => 'db-s3cret']]]];
        $this->app->appid = 'app-1';
    }

    protected function tearDown(): void
    {
        if ($this->previousConf === null) {
            unset($this->app->conf);
        } else {
            $this->app->conf = $this->previousConf;
        }
    }

    public function test_json_encode_leaves_out_the_configuration(): void
    {
        $json = (string) json_encode($this->app);

        $this->assertStringNotContainsString('db-s3cret', $json);
        $this->assertSame(['appid' => 'app-1'], json_decode($json, true));
    }

    public function test_dumps_leave_out_the_configuration(): void
    {
        $this->assertStringNotContainsString('db-s3cret', print_r($this->app, true));

        ob_start();
        var_dump($this->app);
        $this->assertStringNotContainsString('db-s3cret', (string) ob_get_clean());
    }
}
