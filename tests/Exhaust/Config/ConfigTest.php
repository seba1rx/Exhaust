<?php

declare(strict_types=1);

namespace tests\Exhaust\Config;

use Exhaust\Config\Config;
use Exhaust\Config\Env;
use Exhaust\Config\MissingEnvironmentException;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private string $dir;

    /** @var array<int, string> */
    private array $vars = ['EXH_T_HOST', 'EXH_T_QUOTED', 'EXH_T_REF', 'EXH_T_EMPTY', 'EXH_T_REAL', 'APP_ENV'];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/exhaust-config-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->clearVars();
    }

    protected function tearDown(): void
    {
        $this->clearVars();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function clearVars(): void
    {
        foreach ($this->vars as $var) {
            putenv($var);
            unset($_ENV[$var], $_SERVER[$var]);
        }
    }

    public function test_env_loads_file_and_real_env_wins(): void
    {
        file_put_contents($this->dir . '/.env', "EXH_T_HOST=db\nEXH_T_QUOTED=\"a b # not a comment\"\nEXH_T_REF=\${EXH_T_HOST}:3306\nEXH_T_REAL=from-file\n# comment\n");
        putenv('EXH_T_REAL=from-env');
        $_ENV['EXH_T_REAL'] = $_SERVER['EXH_T_REAL'] = 'from-env';

        Env::load($this->dir, ['EXH_T_HOST']);

        $this->assertSame('db', env('EXH_T_HOST'));
        $this->assertSame('a b # not a comment', env('EXH_T_QUOTED'));
        $this->assertSame('db:3306', env('EXH_T_REF'));
        $this->assertSame('from-env', env('EXH_T_REAL'));
    }

    public function test_missing_required_variables_are_listed(): void
    {
        file_put_contents($this->dir . '/.env', "EXH_T_EMPTY=\n");

        try {
            Env::load($this->dir, ['EXH_T_EMPTY', 'EXH_T_HOST']);
            $this->fail('expected MissingEnvironmentException');
        } catch (MissingEnvironmentException $e) {
            $this->assertStringContainsString('EXH_T_EMPTY, EXH_T_HOST', $e->getMessage());
        }
    }

    public function test_missing_file_is_fine_and_app_env_is_validated(): void
    {
        Env::load($this->dir);
        $this->assertSame('production', Env::environment());
        $this->assertTrue(Env::isProduction());

        file_put_contents($this->dir . '/.env', "APP_ENV=prod\n");
        $this->expectException(MissingEnvironmentException::class);
        Env::load($this->dir);
    }

    public function test_env_without_app_env_is_production_but_not_defined(): void
    {
        file_put_contents($this->dir . '/.env', "EXH_T_HOST=db\n");

        Env::load($this->dir);

        $this->assertNull(env('APP_ENV'));
        $this->assertSame('production', Env::environment());
        $this->assertTrue(Env::isProduction());
    }

    public function test_invalid_app_env_fails_even_when_not_required(): void
    {
        file_put_contents($this->dir . '/.env', "APP_ENV=qa\n");

        $this->expectException(MissingEnvironmentException::class);
        $this->expectExceptionMessage("APP_ENV='qa' is not valid");
        Env::load($this->dir, []);
    }

    public function test_config_get_with_dot_notation(): void
    {
        $conf = (object) ['db' => (object) ['hosts' => ['a', 'b']], 'arr' => ['x' => ['y' => 1]]];

        $this->assertSame('b', Config::get($conf, 'db.hosts.1'));
        $this->assertSame(1, Config::get($conf, 'arr.x.y'));
        $this->assertSame('d', Config::get($conf, 'db.port', 'd'));
        $this->assertNull(Config::get(null, 'a'));
    }

    public function test_cache_round_trip_and_clear(): void
    {
        file_put_contents($this->dir . '/config.php', '<?php return ["a" => 1, "b" => ["c" => true]];');
        $cache = $this->dir . '/cache/config.php';

        Config::cache(Config::load($this->dir . '/config.php'), $cache);
        file_put_contents($this->dir . '/config.php', '<?php return ["a" => 2];');

        $this->assertSame(['a' => 1, 'b' => ['c' => true]], Config::load($this->dir . '/config.php', $cache), 'cache wins');
        $this->assertTrue(Config::clear($cache));
        $this->assertSame(['a' => 2], Config::load($this->dir . '/config.php', $cache));
        $this->assertFalse(Config::clear($cache));
    }

    public function test_closures_are_not_cacheable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('config.schedule');
        Config::cache(['schedule' => fn () => null], $this->dir . '/c.php');
    }
}
