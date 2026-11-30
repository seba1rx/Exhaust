<?php

declare(strict_types=1);

namespace tests\Exhaust\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Seba1rx\SessionAdmin\Exceptions\SessionAdminException;
use tests\Exhaust\Fixtures\PhpServer;

/**
 * Every request must send exactly one session cookie, with HttpOnly (and
 * Secure under HTTPS). Login and logout on a released (read-only) session
 * must also hand the browser the new id, so what is written afterwards is
 * not lost, and no earlier id may stay authenticated.
 */
#[Group('integration')]
final class SessionCookieTest extends TestCase
{
    /**
     * Starts the session manager like bootstrap.php does. Strict mode (the
     * production setting) is on by default.
     *
     * Random rotation is off by default; ?rotate=1 forces it. The class is final,
     * so the protected property is set by reflection.
     */
    private const START = <<<'PHP'
        <?php
        require __DIR__ . '/preamble.php';
        ini_set('session.use_strict_mode', $_GET['strict'] ?? '1');
        if (isset($_GET['https'])) { $_SERVER['HTTPS'] = 'on'; }
        ob_start();
        $session = new Exhaust\Session\ExhaustSessionAdmin(['sessionLifetime' => 3600]);
        if (isset($_GET['rotate'])) { (new ReflectionProperty($session, 'rotationChance'))->setValue($session, 100); }
        $session->activateSession();

        PHP;

    private ?PhpServer $server = null;

    protected function setUp(): void
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('Needs ext-curl');
        }
        $this->server = PhpServer::start([
            'guest.php' => self::START . 'echo json_encode(["isUser" => $_SESSION["sessionadmin"]["isUser"] ?? null]);',
            'login.php' => self::START . '$session->createUserSession(5); echo "in";',
            'logout.php' => self::START . '$session->terminate(); echo json_encode(["isUser" => $_SESSION["sessionadmin"]["isUser"] ?? null]);',
            'readonly.php' => self::START . '$session->release(); echo "read";',
            'readonly-write.php' => self::START . '$session->release(); $session->write(fn () => $_SESSION["x"] = 1); echo "written";',
            'readonly-login.php' => self::START . '$session->release(); $session->createUserSession(7); echo "in";',
            'readonly-logout.php' => self::START . '$session->release(); $session->terminate(); $_SESSION["flash"] = "bye"; echo json_encode(["isUser" => $_SESSION["sessionadmin"]["isUser"] ?? null]);',
            'late-login.php' => self::START . 'while (ob_get_level() > 0) { ob_end_flush(); } echo " "; flush(); $threw = null; try { $session->createUserSession(5); } catch (Throwable $e) { $threw = $e::class; } echo json_encode(["threw" => $threw, "isUser" => $_SESSION["sessionadmin"]["isUser"] ?? null]);',
            // reads the stored data without activateSession(), which rebuilds guest sessions
            'show.php' => "<?php\nrequire __DIR__ . '/preamble.php';\nini_set('session.use_strict_mode', '1');\nsession_name('SESSION');\nsession_start(['read_and_close' => true]);\necho json_encode(['flash' => \$_SESSION['flash'] ?? null, 'isUser' => \$_SESSION['sessionadmin']['isUser'] ?? null, 'id_user' => \$_SESSION['sessionadmin']['id_user'] ?? null]);",
        ]);
        if ($this->server === null) {
            $this->markTestSkipped('php -S did not start');
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /**
     * Requests a page.
     *
     * @param string $path
     * @param string|null $sessionId
     * @return array{status: int, cookies: array<int, string>, lines: array<int, string>, body: string} cookies = ids, lines = whole Set-Cookie values
     */
    private function get(string $path, ?string $sessionId = null): array
    {
        $handle = curl_init($this->server->url($path));
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
        if ($sessionId !== null) {
            curl_setopt($handle, CURLOPT_COOKIE, 'SESSION=' . $sessionId);
        }
        $response = (string) curl_exec($handle);
        $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);

        preg_match_all('/^Set-Cookie:\s*(SESSION=([^;\r\n]*)[^\r\n]*)/mi', substr($response, 0, $headerSize), $m);
        return [
            'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'cookies' => $m[2],
            'lines' => $m[1],
            'body' => substr($response, $headerSize),
        ];
    }

    /**
     * Asserts the response sent exactly one session cookie, with HttpOnly.
     *
     * @param array{status: int, cookies: array<int, string>, lines: array<int, string>, body: string} $response
     * @param bool $secure whether Secure must be present
     * @return string the session id of that cookie
     */
    private function assertOneSessionCookie(array $response, bool $secure = false): string
    {
        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertCount(1, $response['lines'], "exactly one session cookie:\n" . implode("\n", $response['lines']));

        $attributes = array_map(static fn (string $a): string => strtolower(trim($a)), explode(';', $response['lines'][0]));
        $this->assertContains('httponly', $attributes);
        $this->assertContains('path=/', $attributes);
        $this->assertContains('domain=127.0.0.1', $attributes, 'same domain in every cookie, or the browser keeps two');
        $this->assertSame($secure, in_array('secure', $attributes, true), 'Secure only under HTTPS');
        $this->assertNotSame('', $response['cookies'][0]);

        return $response['cookies'][0];
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2: string}> */
    public static function requests(): iterable
    {
        foreach (['strict' => 'strict=1', 'non-strict' => 'strict=0', 'https' => 'strict=1&https=1'] as $name => $query) {
            yield "first guest request, {$name}" => ['guest.php', null, $query];
            yield "normal guest request, {$name}" => ['guest.php', 'guest', $query];
            yield "normal user request, {$name}" => ['guest.php', 'user', $query];
            yield "login, {$name}" => ['login.php', 'guest', $query];
            yield "logout, {$name}" => ['logout.php', 'user', $query];
            yield "read-only request, {$name}" => ['readonly.php', 'user', $query];
            yield "write on released session, {$name}" => ['readonly-write.php', 'user', $query];
            yield "login on released session, {$name}" => ['readonly-login.php', 'guest', $query];
            yield "logout on released session, {$name}" => ['readonly-logout.php', 'user', $query];
        }
    }

    #[DataProvider('requests')]
    public function test_one_http_only_session_cookie_per_request(string $page, ?string $as, string $query): void
    {
        $secure = str_contains($query, 'https');
        $id = null;
        if ($as !== null) {
            $id = $this->assertOneSessionCookie($this->get("/guest.php?{$query}"), $secure);
        }
        if ($as === 'user') {
            $id = $this->assertOneSessionCookie($this->get("/login.php?{$query}", $id), $secure);
        }

        $this->assertOneSessionCookie($this->get("/{$page}?{$query}", $id), $secure);
    }

    public function test_normal_request_refreshes_the_same_id(): void
    {
        $guest = $this->assertOneSessionCookie($this->get('/guest.php'));

        $this->assertSame($guest, $this->assertOneSessionCookie($this->get('/guest.php', $guest)));
    }

    public function test_logout_on_released_session_sends_the_new_id_once(): void
    {
        $original = $this->assertOneSessionCookie($this->get('/login.php'));

        $new = $this->assertOneSessionCookie($this->get('/readonly-logout.php', $original));
        $this->assertNotSame($original, $new);

        $this->assertSame(['flash' => 'bye', 'isUser' => false, 'id_user' => null], json_decode($this->get('/show.php', $new)['body'], true));
        $this->assertSame(['flash' => null, 'isUser' => null, 'id_user' => null], json_decode($this->get('/show.php', $original)['body'], true), 'the old id holds nothing');
    }

    public function test_login_on_released_session_sends_the_regenerated_id_once(): void
    {
        $guest = $this->assertOneSessionCookie($this->get('/guest.php'));

        $user = $this->assertOneSessionCookie($this->get('/readonly-login.php', $guest));
        $this->assertNotSame($guest, $user);

        $this->assertSame(['flash' => null, 'isUser' => true, 'id_user' => 7], json_decode($this->get('/show.php', $user)['body'], true));
    }

    /**
     * Tells whether a request with a session id is authenticated.
     *
     * @param string $id
     * @param string $query
     * @return bool
     */
    private function isUser(string $id, string $query): bool
    {
        $response = $this->get("/guest.php?{$query}", $id);
        $this->assertSame(200, $response['status'], $response['body']);
        $state = json_decode($response['body'], true);
        $this->assertIsBool($state['isUser'] ?? null, $response['body']);
        return $state['isUser'];
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function flows(): iterable
    {
        foreach (['strict' => 'strict=1', 'non-strict' => 'strict=0'] as $name => $query) {
            yield "open session, {$name}" => ['', $query];
            yield "released session, {$name}" => ['readonly-', $query];
        }
    }

    #[DataProvider('flows')]
    public function test_the_guest_id_is_not_authenticated_after_login(string $prefix, string $query): void
    {
        $guest = $this->assertOneSessionCookie($this->get("/guest.php?{$query}"));
        $user = $this->assertOneSessionCookie($this->get("/{$prefix}login.php?{$query}", $guest));

        $this->assertNotSame($guest, $user);
        $this->assertTrue($this->isUser($user, $query));
        $this->assertFalse($this->isUser($guest, $query), 'session fixation');
    }

    #[DataProvider('flows')]
    public function test_logout_ends_as_guest_with_a_new_id(string $prefix, string $query): void
    {
        $user = $this->assertOneSessionCookie($this->get("/login.php?{$query}"));
        $this->assertTrue($this->isUser($user, $query));

        $logout = $this->get("/{$prefix}logout.php?{$query}", $user);
        $guest = $this->assertOneSessionCookie($logout);

        $this->assertSame(['isUser' => false], json_decode($logout['body'], true));
        $this->assertNotSame($user, $guest);
        $this->assertFalse($this->isUser($user, $query));
        $this->assertFalse($this->isUser($guest, $query));
    }

    #[DataProvider('flows')]
    public function test_logout_in_a_request_that_rotates_the_id_leaves_no_id_authenticated(string $prefix, string $query): void
    {
        $guest = $this->assertOneSessionCookie($this->get("/guest.php?{$query}"));
        $first = $this->assertOneSessionCookie($this->get("/login.php?{$query}", $guest));
        $second = $this->assertOneSessionCookie($this->get("/guest.php?{$query}&rotate=1", $first));
        $this->assertNotSame($first, $second, 'the rotation happened');
        $this->assertTrue($this->isUser($second, $query));

        $logout = $this->get("/{$prefix}logout.php?{$query}&rotate=1", $second);
        $last = $this->assertOneSessionCookie($logout);

        $this->assertSame(['isUser' => false], json_decode($logout['body'], true));
        foreach ([$guest, $first, $second, $last] as $i => $id) {
            $this->assertFalse($this->isUser($id, $query), "id #{$i} is still authenticated");
        }
    }

    #[TestWith(['strict=1'])]
    #[TestWith(['strict=0'])]
    public function test_login_after_output_throws_and_does_not_authenticate(string $query): void
    {
        $guest = $this->assertOneSessionCookie($this->get("/guest.php?{$query}"));

        $login = $this->get("/late-login.php?{$query}", $guest);

        $this->assertSame(['threw' => SessionAdminException::class, 'isUser' => false], json_decode($login['body'], true), $login['body']);
        $this->assertFalse($this->isUser($guest, $query));
    }
}
