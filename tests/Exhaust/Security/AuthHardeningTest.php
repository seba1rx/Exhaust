<?php

declare(strict_types=1);

namespace tests\Exhaust\Security;

use Exhaust\Cache\ArrayCache;
use Exhaust\Exceptions\HttpException;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Http\ClientIp;
use Exhaust\Http\Middleware\RequireCredentialVersion;
use Exhaust\Http\Middleware\VerifyCsrfToken;
use Exhaust\Request\Request;
use Exhaust\Security\CredentialVersion;
use Exhaust\Security\Csrf;
use Exhaust\Security\LoginThrottle;
use Exhaust\Security\Password;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

final class AuthHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function ok(): \Closure
    {
        return static fn (): string => 'ok';
    }

    // --- Password ---

    public function test_password_rejects_what_bcrypt_would_truncate(): void
    {
        $long = str_repeat('a', 72) . 'X';
        $this->assertTrue(Password::tooLong($long));
        $this->assertTrue(Password::tooLong(str_repeat('ñ', 37)), '74 bytes');
        $this->assertFalse(Password::tooLong(str_repeat('a', 72)));

        $hash = Password::hash(str_repeat('a', 72), 4);
        $this->assertTrue(Password::verify(str_repeat('a', 72), $hash));
        $this->assertFalse(Password::verify($long, $hash), 'a longer password must not match by its prefix');
        $this->assertFalse(Password::verify('x', null));

        $this->expectException(\InvalidArgumentException::class);
        Password::hash($long);
    }

    // --- ClientIp ---

    public function test_client_ip_trusts_forwarded_for_only_behind_trusted_proxies(): void
    {
        $direct = Request::create('GET', '/', ['X-Forwarded-For' => '1.2.3.4'], '', ['REMOTE_ADDR' => '203.0.113.9']);
        $this->assertSame('203.0.113.9', ClientIp::of($direct, ['10.0.0.0/8']), 'a client can not choose its IP');

        $proxied = Request::create('GET', '/', ['X-Forwarded-For' => '6.6.6.6, 198.51.100.7, 10.0.0.5'], '', ['REMOTE_ADDR' => '10.0.0.2']);
        $this->assertSame('198.51.100.7', ClientIp::of($proxied, ['10.0.0.0/8']), 'right-most untrusted hop');

        $mapped = Request::create('GET', '/', [], '', ['REMOTE_ADDR' => '::ffff:203.0.113.9']);
        $this->assertSame('203.0.113.9', ClientIp::of($mapped, []));

        $garbage = Request::create('GET', '/', ['X-Forwarded-For' => '1.2.3.4, nonsense'], '', ['REMOTE_ADDR' => '10.0.0.2']);
        $this->assertSame('10.0.0.2', ClientIp::of($garbage, ['10.0.0.0/8']));
    }

    public function test_ip_buckets_group_ipv6_by_64(): void
    {
        $this->assertSame('2001:db8:1:2::/64', ClientIp::bucket('2001:db8:1:2:aaaa::1'));
        $this->assertSame(ClientIp::bucket('2001:db8:1:2::9'), ClientIp::bucket('2001:db8:1:2:ffff::1'));
        $this->assertSame('203.0.113.9', ClientIp::bucket('203.0.113.9'));
    }

    // --- LoginThrottle ---

    public function test_throttle_blocks_without_extending_and_success_clears(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 3, decaySeconds: 60, store: new ArrayCache());

        for ($i = 0; $i < 3; $i++) {
            $this->assertNotNull($throttle->attempt('Ana ', '203.0.113.9'));
        }
        $this->assertNull($throttle->attempt('ana', '203.0.113.9'), 'identifier is normalized');
        $this->assertNull($throttle->attempt('ana', '203.0.113.9'));
        $this->assertGreaterThan(0, $throttle->retryAfter('ana', '203.0.113.9'));
        $this->assertNotNull($throttle->attempt('ana', '198.51.100.1'), 'other IP, other counter');

        $throttle->clear('ana', '203.0.113.9');
        $attempt = $throttle->attempt('ana', '203.0.113.9');
        $this->assertNotNull($attempt);
        $attempt->succeeded();
        $this->assertSame(0, $throttle->retryAfter('ana', '203.0.113.9'));
    }

    public function test_optional_per_ip_limit(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 10, decaySeconds: 60, maxPerIp: 2, store: new ArrayCache());

        $this->assertNotNull($throttle->attempt('a', '203.0.113.9'));
        $this->assertNotNull($throttle->attempt('b', '203.0.113.9'));
        $this->assertNull($throttle->attempt('c', '203.0.113.9'), 'same IP, any identifier');
    }

    public function test_per_identifier_limit_stops_attempts_from_many_ips(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 5, decaySeconds: 60, store: new ArrayCache(), maxPerIdentifier: 8);

        $allowed = 0;
        for ($i = 1; $i <= 50; $i++) {
            $allowed += $throttle->attempt($i % 2 ? 'Ana ' : 'ana', "203.0.113.{$i}") !== null ? 1 : 0;
        }

        $this->assertSame(8, $allowed);
        $this->assertGreaterThan(0, $throttle->retryAfter('ana', '198.51.100.1'), 'blocked from an IP never seen');
        $this->assertNotNull($throttle->attempt('bea', '203.0.113.1'), 'other identifiers are not affected');
    }

    public function test_per_identifier_limit_does_not_count_successful_logins(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 5, decaySeconds: 60, store: new ArrayCache(), maxPerIdentifier: 3);

        for ($i = 0; $i < 10; $i++) {
            $attempt = $throttle->attempt('ana', '203.0.113.9');
            $this->assertNotNull($attempt, "login {$i}");
            $attempt->succeeded();
        }
    }

    public function test_a_success_does_not_forget_the_failures_of_other_ips(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 5, decaySeconds: 60, store: new ArrayCache(), maxPerIdentifier: 3);

        $throttle->attempt('ana', '203.0.113.1');
        $throttle->attempt('ana', '203.0.113.2');
        $throttle->attempt('ana', '198.51.100.1')->succeeded();

        $this->assertNotNull($throttle->attempt('ana', '203.0.113.3'));
        $this->assertNull($throttle->attempt('ana', '203.0.113.4'));
    }

    public function test_an_attempt_blocked_by_one_limit_counts_in_none(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 2, decaySeconds: 60, maxPerIp: 10, store: new ArrayCache(), maxPerIdentifier: 4);
        $throttle->attempt('ana', '203.0.113.1');
        $throttle->attempt('ana', '203.0.113.1');
        for ($i = 0; $i < 10; $i++) {
            $this->assertNull($throttle->attempt('ana', '203.0.113.1'));
        }

        $this->assertNotNull($throttle->attempt('ana', '203.0.113.2'));
        $this->assertNotNull($throttle->attempt('ana', '203.0.113.2'));
        $this->assertNull($throttle->attempt('ana', '203.0.113.3'), 'four allowed attempts reached the identifier limit');
    }

    public function test_clear_identifier_unblocks_every_ip(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 2, decaySeconds: 60, store: new ArrayCache(), maxPerIdentifier: 4);
        foreach (['203.0.113.1', '203.0.113.2'] as $ip) {
            $throttle->attempt('ana', $ip);
            $throttle->attempt('ana', $ip);
        }
        $throttle->attempt('bea', '203.0.113.1');
        $throttle->attempt('bea', '203.0.113.1');
        $this->assertNull($throttle->attempt('ana', '203.0.113.1'));

        $throttle->clearIdentifier(' ANA');

        foreach (['203.0.113.1', '203.0.113.2'] as $ip) {
            $this->assertSame(0, $throttle->retryAfter('ana', $ip));
            $this->assertNotNull($throttle->attempt('ana', $ip));
        }
        $this->assertNull($throttle->attempt('bea', '203.0.113.1'), 'other identifiers stay blocked');

        // the limit works again after clearing, and can be cleared again
        $throttle->attempt('ana', '203.0.113.1');
        $this->assertNull($throttle->attempt('ana', '203.0.113.1'));
        $throttle->clearIdentifier('ana');
        $this->assertNotNull($throttle->attempt('ana', '203.0.113.1'));
    }

    public function test_clear_identifier_works_without_a_per_identifier_limit(): void
    {
        $throttle = new LoginThrottle(maxAttempts: 1, decaySeconds: 60, store: new ArrayCache());
        $throttle->attempt('ana', '203.0.113.1');
        $this->assertNull($throttle->attempt('ana', '203.0.113.1'));

        $throttle->clearIdentifier('ana');

        $this->assertNotNull($throttle->attempt('ana', '203.0.113.1'));
    }

    public function test_concurrent_attempts_never_verify_more_than_the_limit(): void
    {
        $dir = sys_get_temp_dir() . '/exhaust-throttle-' . bin2hex(random_bytes(4));
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $script = $dir . '.php';
        file_put_contents($script, "<?php require {$autoload};\n"
            . "\$t = new Exhaust\\Security\\LoginThrottle(5, 60, null, 'login', new Exhaust\\Cache\\FileCache(" . var_export($dir, true) . "));\n"
            . "echo \$t->attempt('ana', '203.0.113.9') === null ? 'blocked' : 'verified';\n");

        $processes = [];
        for ($i = 0; $i < 20; $i++) {
            $processes[] = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $script], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $outputs[] = $pipes[1];
        }
        $verified = 0;
        foreach ($processes as $i => $process) {
            $verified += trim((string) stream_get_contents($outputs[$i])) === 'verified' ? 1 : 0;
            proc_close($process);
        }
        unlink($script);
        exec('rm -rf ' . escapeshellarg($dir));

        $this->assertSame(5, $verified);
    }

    // --- CSRF ---

    public function test_csrf_middleware_lets_safe_methods_pass_and_checks_the_rest(): void
    {
        $_SESSION[Csrf::SESSION_KEY] = str_repeat('a', 64);
        $mw = new VerifyCsrfToken();

        $this->assertSame('ok', $mw->handle(Request::create('GET', '/x'), $this->ok()));
        $this->assertSame('ok', $mw->handle(Request::create('POST', '/x', ['X-CSRF-Token' => str_repeat('a', 64)]), $this->ok()));
        $this->assertSame('ok', $mw->handle(Request::create('POST', '/x', [], ['_token' => str_repeat('a', 64)]), $this->ok()));

        foreach ([[], ['X-CSRF-Token' => 'wrong']] as $headers) {
            try {
                $mw->handle(Request::create('DELETE', '/x', $headers), $this->ok());
                $this->fail('accepted');
            } catch (HttpException $e) {
                $this->assertSame(419, $e->getStatus());
            }
        }

        $_SESSION = [];
        $this->assertFalse(VerifyCsrfToken::passes(Request::create('POST', '/x', ['X-CSRF-Token' => ''])), 'no session token never passes');
    }

    public function test_csrf_token_lives_in_the_session_and_needs_one(): void
    {
        $result = Subprocess::run(<<<'PHP'
            session_save_path(sys_get_temp_dir());
            $out = [];
            try { Exhaust\Security\Csrf::token(); } catch (LogicException) { $out[] = 'needs session'; }
            session_start();
            $a = Exhaust\Security\Csrf::token();
            $out[] = strlen($a) === 64 && Exhaust\Security\Csrf::token() === $a ? 'stable' : 'changed';
            $out[] = str_contains(Exhaust\Security\Csrf::metaTag(), 'content="' . $a . '"') ? 'meta' : 'no meta';
            $out[] = Exhaust\Security\Csrf::rotate() !== $a ? 'rotated' : 'same';
            session_destroy();
            echo json_encode($out);
            PHP);

        $this->assertSame(['needs session', 'stable', 'meta', 'rotated'], $result);
    }

    public function test_request_csrf_config_protects_spa_routes_only(): void
    {
        $result = Subprocess::run(<<<'PHP'
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            ini_set('error_log', '/dev/null');
            final class CsrfController { public function save(): array { Exhaust\Response\Commands::html('a', 'saved'); return Exhaust\Response\Commands::all(); } }
            $routes = new Exhaust\Routing\Route();
            $routes->post('/save', [CsrfController::class, 'save'])->name('save');
            $routes->post('/hook', [CsrfController::class, 'save'])->api()->name('hook');
            $app = app();
            $app->conf = (object) ['request' => (object) ['csrf' => true], 'debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
            $app->router = new Exhaust\Routing\Router($routes->all());
            $app->sessionManager = null;
            $_SESSION[Exhaust\Security\Csrf::SESSION_KEY] = str_repeat('b', 64);
            $out = [];
            foreach ([['/save', []], ['/save', ['X-CSRF-Token' => str_repeat('b', 64)]], ['/hook', []]] as [$path, $headers]) {
                $app->request = Exhaust\Request\Request::create('POST', $path, ['X-Requested-With' => 'fetch'] + $headers);
                $out[] = $app->handle()->getStatus();
            }
            echo json_encode($out);
            PHP);

        $this->assertSame([419, 200, 200], $result);
    }

    // --- Credential version ---

    public function test_outdated_sessions_are_rejected(): void
    {
        $mw = new RequireCredentialVersion(fn (int|string $id) => $id === 5 ? 3 : null);

        $this->assertSame('ok', $mw->handle(Request::create('GET', '/'), $this->ok()), 'guests pass');

        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 5];
        CredentialVersion::remember(3);
        $this->assertSame('ok', $mw->handle(Request::create('GET', '/'), $this->ok()));

        CredentialVersion::remember(2);
        $this->expectException(UnauthorizedHttpException::class);
        $mw->handle(Request::create('GET', '/'), $this->ok());
    }

    public function test_deleted_user_is_rejected(): void
    {
        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 9];
        CredentialVersion::remember(1);

        $this->expectException(UnauthorizedHttpException::class);
        (new RequireCredentialVersion(fn () => null))->handle(Request::create('GET', '/'), $this->ok());
    }

    public function test_the_resolver_can_be_a_static_method_string(): void
    {
        $mw = new RequireCredentialVersion(CredentialVersionSource::class . '::current');

        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 5];
        CredentialVersion::remember(3);
        $this->assertSame('ok', $mw->handle(Request::create('GET', '/'), $this->ok()));

        CredentialVersion::remember(2);
        $this->expectException(UnauthorizedHttpException::class);
        $mw->handle(Request::create('GET', '/'), $this->ok());
    }

    public function test_the_resolver_can_be_an_invocable_class(): void
    {
        $mw = new RequireCredentialVersion(InvocableCredentialVersionSource::class);

        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 5];
        CredentialVersion::remember(3);
        $this->assertSame('ok', $mw->handle(Request::create('GET', '/'), $this->ok()));
    }

    public function test_the_credentials_alias_takes_the_resolver_from_the_spec(): void
    {
        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 5];
        CredentialVersion::remember(2);

        try {
            \Exhaust\Http\Pipeline::run(
                Request::create('GET', '/'),
                ['credentials:' . CredentialVersionSource::class . '::current'],
                $this->ok(),
            );
            $this->fail('an outdated session must be rejected');
        } catch (UnauthorizedHttpException) {
        }

        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 5];
        CredentialVersion::remember(3);
        $this->assertSame('ok', \Exhaust\Http\Pipeline::run(
            Request::create('GET', '/'),
            ['credentials:' . CredentialVersionSource::class . '::current'],
            $this->ok(),
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidResolvers(): iterable
    {
        yield 'unknown class' => ['App\Nope'];
        yield 'unknown method' => [CredentialVersionSource::class . '::nope'];
        yield 'instance method' => [CredentialVersionSource::class . '::instanceMethod'];
        yield 'not invocable' => [CredentialVersion::class];
        yield 'empty' => [''];
        yield 'abstract class' => [AbstractCredentialVersionSource::class];
        yield 'constructor with arguments' => [CredentialVersionSourceWithArguments::class];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidResolvers')]
    public function test_an_unusable_resolver_string_fails_at_construction(string $resolver): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RequireCredentialVersion($resolver);
    }
}

/** Static resolver used by the credential version tests */
final class CredentialVersionSource
{
    public static function current(int|string $id): ?int
    {
        return $id === 5 ? 3 : null;
    }

    public function instanceMethod(int|string $id): ?int
    {
        return 3;
    }
}

/** Invocable resolver used by the credential version tests */
final class InvocableCredentialVersionSource
{
    public function __invoke(int|string $id): ?int
    {
        return $id === 5 ? 3 : null;
    }
}

/** Abstract invocable: can not be built */
abstract class AbstractCredentialVersionSource
{
    public function __invoke(int|string $id): ?int
    {
        return 3;
    }
}

/** Invocable that needs constructor arguments: can not be built from its name */
final class CredentialVersionSourceWithArguments
{
    public function __construct(private readonly int $version)
    {
    }

    public function __invoke(int|string $id): ?int
    {
        return $this->version;
    }
}
