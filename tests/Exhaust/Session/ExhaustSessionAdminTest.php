<?php

declare(strict_types=1);

namespace tests\Exhaust\Session;

use Exhaust\Contracts\ReleasableSessionBlueprint;
use Exhaust\Session\ExhaustSessionAdmin;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * Real PHP sessions need a fresh process: each test runs in a subprocess
 * with its own save_path and buffered output (so cookies can be sent).
 */
final class ExhaustSessionAdminTest extends TestCase
{
    /**
     * Runs a scenario after activateSession(); $s, $id and $file() are in scope.
     *
     * @param string $scenario PHP code that sets $out (array)
     * @return array<mixed>
     */
    private static function scenario(string $scenario): array
    {
        return Subprocess::run(<<<PHP
            \$dir = sys_get_temp_dir() . '/exhaust-sess-' . bin2hex(random_bytes(4));
            mkdir(\$dir);
            session_save_path(\$dir);
            ob_start();
            \$s = new Exhaust\Session\ExhaustSessionAdmin(['sessionLifetime' => 3600]);
            \$s->activateSession();
            \$id = session_id();
            \$file = function (?string \$sid = null) use (\$dir, &\$id): string {
                clearstatcache();
                return (string) @file_get_contents(\$dir . '/sess_' . (\$sid ?? \$id));
            };
            \$out = [];
            {$scenario}
            while (ob_get_level() > 0) { ob_end_clean(); }
            exec('rm -rf ' . escapeshellarg(\$dir));
            echo "\n" . json_encode(\$out);
            PHP);
    }

    public function test_implements_the_contract(): void
    {
        $this->assertInstanceOf(ReleasableSessionBlueprint::class, new ExhaustSessionAdmin());
    }

    public function test_release_persists_the_timestamps_written_by_activate(): void
    {
        // a user session keeps the timestamps (guest sessions are rebuilt by the library on activate)
        $out = self::scenario(<<<'PHP'
            $s->createUserSession(7);
            $id = session_id();
            $s->release();
            $saved = $file();
            $out = ['released' => $s->isReleased(), 'status' => session_status(), 'saved' => str_contains($saved, 'time_atRequest') && str_contains($saved, 'uniqueId'), 'readable' => isset($_SESSION['sessionadmin'])];
            PHP);

        $this->assertSame(['released' => true, 'status' => PHP_SESSION_NONE, 'saved' => true, 'readable' => true], $out);
    }

    public function test_write_persists_and_releases_again(): void
    {
        $out = self::scenario(<<<'PHP'
            $s->release();
            $result = $s->write(function () { $_SESSION['cart'] = 'saved-value'; return 7; });
            $out = ['result' => $result, 'released' => $s->isReleased(), 'saved' => str_contains($file(), 'saved-value')];
            PHP);

        $this->assertSame(['result' => 7, 'released' => true, 'saved' => true], $out);
    }

    public function test_writes_after_release_are_lost(): void
    {
        $out = self::scenario(<<<'PHP'
            $s->release();
            $_SESSION['lost'] = 'lost-value';
            $out['modified'] = $s->modifiedWhileReleased();
            $s->reopen();
            $out += ['after_reopen' => isset($_SESSION['lost']), 'saved' => str_contains($file(), 'lost-value'), 'released' => $s->isReleased()];
            PHP);

        $this->assertSame(['modified' => true, 'after_reopen' => false, 'saved' => false, 'released' => false], $out);
    }

    public function test_reopen_after_output_throws(): void
    {
        $out = self::scenario(<<<'PHP'
            $s->release();
            ob_end_flush();
            echo "output\n";
            try {
                $s->reopen();
                $out = ['thrown' => false];
            } catch (Exhaust\Session\SessionReopenException $e) {
                $out = ['thrown' => true, 'hint' => str_contains($e->getMessage(), 'ob_start()')];
            }
            PHP);

        $this->assertSame(['thrown' => true, 'hint' => true], $out);
    }

    public function test_login_and_logout_reopen_a_released_session(): void
    {
        $out = self::scenario(<<<'PHP'
            $s->release();
            $s->createUserSession(42);
            $newId = session_id();
            $out['login'] = ['active' => session_status() === PHP_SESSION_ACTIVE, 'regenerated' => $newId !== $id, 'user' => $_SESSION['sessionadmin']['id_user'] ?? null];
            $s->release();
            $out['saved'] = str_contains($file($newId), 'id_user|i:42') || str_contains($file($newId), 's:7:"id_user";i:42');
            $s->terminate();
            $out['logout'] = ['active' => session_status() === PHP_SESSION_ACTIVE, 'guest' => ($_SESSION['sessionadmin']['isUser'] ?? null) === false];
            PHP);

        $this->assertSame(['active' => true, 'regenerated' => true, 'user' => 42], $out['login']);
        $this->assertTrue($out['saved']);
        $this->assertSame(['active' => true, 'guest' => true], $out['logout']);
    }

    public function test_reopen_keeps_session_cookies_enabled(): void
    {
        $out = self::scenario(<<<'PHP'
            $before = ini_get('session.use_cookies');
            $s->release();
            $s->reopen();
            $out = ['before' => $before, 'after' => ini_get('session.use_cookies')];
            PHP);

        $this->assertSame('1', $out['before']);
        $this->assertSame($out['before'], $out['after']);
    }

    public function test_double_release_and_reopen_without_release_are_noops(): void
    {
        $out = self::scenario(<<<'PHP'
            $s->reopen();
            $out['still_active'] = session_status() === PHP_SESSION_ACTIVE && session_id() === $id && !$s->isReleased();
            $s->release();
            $s->release();
            $out['released'] = $s->isReleased() && session_status() === PHP_SESSION_NONE;
            $s->reopen();
            $out['reopened'] = session_status() === PHP_SESSION_ACTIVE && session_id() === $id;
            PHP);

        $this->assertSame(['still_active' => true, 'released' => true, 'reopened' => true], $out);
    }

    /**
     * ExhaustSessionAdmin is final: the cookie options of sessionadmin 3.0.5 come in through $conf.
     */
    public function test_constructor_takes_the_cookie_options(): void
    {
        $s = new ExhaustSessionAdmin([
            'sessionLifetime' => '600', // from an environment variable
            'secure' => true,
            'sameSite' => 'Strict',
            'trustedProxies' => ['10.0.0.0/8', '::1'],
        ]);
        $read = static fn (string $p): mixed => (new \ReflectionProperty($s, $p))->getValue($s);

        $this->assertSame(600, $read('sessionLifetime'));
        $this->assertTrue($read('secure'));
        $this->assertSame('Strict', $read('sameSite'));
        $this->assertSame(['10.0.0.0/8', '::1'], $read('trustedProxies'));
    }

    public function test_without_cookie_options_sessionadmin_decides(): void
    {
        $s = new ExhaustSessionAdmin();
        $read = static fn (string $p): mixed => (new \ReflectionProperty($s, $p))->getValue($s);

        $this->assertNull($read('secure'), 'null: Secure follows the request (HTTPS or a trusted proxy)');
        $this->assertNull($read('sameSite'), 'null: session.cookie_samesite, else Lax');
        $this->assertSame([], $read('trustedProxies'));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'secure not bool' => [['secure' => 'yes']];
        yield 'sameSite not string' => [['sameSite' => true]];
        yield 'trustedProxies not a list of strings' => [['trustedProxies' => '10.0.0.1']];
        yield 'trustedProxies with a non string' => [['trustedProxies' => [10]]];
        yield 'sessionLifetime not a number' => [['sessionLifetime' => 'one hour']];
    }

    /**
     * The other protected options of sessionadmin also come in through $conf (the class is final).
     */
    public function test_constructor_takes_the_name_rotation_and_keys_options(): void
    {
        $s = new ExhaustSessionAdmin([
            'sessionName' => 'APPSID',
            'rotationChance' => '5',
            'rotationGraceSeconds' => 10,
            'replacedIdTtl' => 0,
            'keys' => ['theme' => 'light'],
        ]);
        $read = static fn (string $p): mixed => (new \ReflectionProperty($s, $p))->getValue($s);

        $this->assertSame('APPSID', $read('sessionName'));
        $this->assertSame(5, $read('rotationChance'));
        $this->assertSame(10, $read('rotationGraceSeconds'));
        $this->assertSame(0, $read('replacedIdTtl'));
        $this->assertSame(['theme' => 'light'], $read('keys'));
    }

    public function test_the_name_and_keys_reach_the_session(): void
    {
        $out = Subprocess::run(<<<'PHP'
            $dir = sys_get_temp_dir() . '/exhaust-sess-' . bin2hex(random_bytes(4));
            mkdir($dir);
            session_save_path($dir);
            ob_start();
            $s = new Exhaust\Session\ExhaustSessionAdmin(['sessionName' => 'APPSID', 'keys' => ['theme' => 'light']]);
            $s->activateSession();
            $out = ['name' => session_name(), 'theme' => $_SESSION['theme'] ?? null];
            while (ob_get_level() > 0) { ob_end_clean(); }
            exec('rm -rf ' . escapeshellarg($dir));
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame(['name' => 'APPSID', 'theme' => 'light'], $out);
    }

    public function test_without_the_other_options_sessionadmin_defaults_stay(): void
    {
        $s = new ExhaustSessionAdmin();
        $read = static fn (string $p): mixed => (new \ReflectionProperty($s, $p))->getValue($s);

        $this->assertSame('SESSION', $read('sessionName'));
        $this->assertSame(0, $read('rotationChance'));
        $this->assertSame(30, $read('rotationGraceSeconds'));
        $this->assertSame(60, $read('replacedIdTtl'));
        $this->assertSame([], $read('keys'));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidOtherOptions(): iterable
    {
        yield 'sessionName empty' => [['sessionName' => '']];
        yield 'sessionName with a separator' => [['sessionName' => 'my=sid']];
        yield 'sessionName only digits' => [['sessionName' => '123']];
        yield 'sessionName not string' => [['sessionName' => 5]];
        yield 'rotationChance over 100' => [['rotationChance' => 101]];
        yield 'rotationChance negative' => [['rotationChance' => -1]];
        yield 'rotationGraceSeconds negative' => [['rotationGraceSeconds' => -5]];
        yield 'replacedIdTtl not a number' => [['replacedIdTtl' => 'a minute']];
        yield 'keys not an array' => [['keys' => 'theme']];
        yield 'keys a list' => [['keys' => ['light']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOtherOptions')]
    public function test_invalid_other_options_are_refused(array $conf): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ExhaustSessionAdmin($conf);
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOptions')]
    public function test_invalid_options_are_refused(array $conf): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ExhaustSessionAdmin($conf);
    }
}
