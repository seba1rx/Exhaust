<?php

declare(strict_types=1);

namespace tests\Exhaust\Session;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\PhpServer;

/**
 * Login and logout on a released (read-only) session must hand the browser
 * the new session id, so what is written afterwards is not lost.
 */
#[Group('integration')]
final class SessionCookieTest extends TestCase
{
    /**
     * Starts the session manager like bootstrap.php does. Strict mode (the
     * production setting) is required: without it PHP reuses the destroyed id
     * that the browser still sends, so a logout never changes the id.
     */
    private const START = <<<'PHP'
        <?php
        require __DIR__ . '/preamble.php';
        ini_set('session.use_strict_mode', '1');
        ob_start();
        $session = new Exhaust\Session\ExhaustSessionAdmin(['sessionLifetime' => 3600]);
        $session->activateSession();

        PHP;

    private ?PhpServer $server = null;

    protected function setUp(): void
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('Needs ext-curl');
        }
        $this->server = PhpServer::start([
            'guest.php' => self::START . 'echo "guest";',
            'login.php' => self::START . '$session->createUserSession(5); echo "in";',
            'readonly-login.php' => self::START . '$session->release(); $session->createUserSession(7); echo "in";',
            'readonly-logout.php' => self::START . '$session->release(); $session->terminate(); $_SESSION["flash"] = "bye"; echo "out";',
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
     * @param string $path
     * @param string|null $sessionId
     * @return array{cookies: array<int, string>, body: string}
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

        preg_match_all('/^Set-Cookie:\s*SESSION=([^;\r\n]+)/mi', substr($response, 0, $headerSize), $m);
        return ['cookies' => $m[1], 'body' => substr($response, $headerSize)];
    }

    public function test_logout_on_released_session_sends_the_new_id_once(): void
    {
        $original = $this->get('/login.php')['cookies'][0] ?? '';
        $this->assertNotSame('', $original);

        $logout = $this->get('/readonly-logout.php', $original);
        $this->assertCount(1, $logout['cookies'], 'exactly one SESSION cookie');
        $this->assertNotSame($original, $logout['cookies'][0]);

        $this->assertSame(['flash' => 'bye', 'isUser' => false, 'id_user' => null], json_decode($this->get('/show.php', $logout['cookies'][0])['body'], true));
        $this->assertSame(['flash' => null, 'isUser' => null, 'id_user' => null], json_decode($this->get('/show.php', $original)['body'], true), 'the old id holds nothing');
    }

    public function test_login_on_released_session_sends_the_regenerated_id(): void
    {
        $guest = $this->get('/guest.php')['cookies'][0] ?? '';
        $this->assertNotSame('', $guest);

        $login = $this->get('/readonly-login.php', $guest);
        // seba1rx/sessionadmin sends the regenerated id twice (PHP's cookie and its own setcookie()),
        // with or without release(); what matters is that no cookie keeps the guest id
        $this->assertNotEmpty($login['cookies']);
        $this->assertSame([$login['cookies'][0]], array_values(array_unique($login['cookies'])));
        $this->assertNotSame($guest, $login['cookies'][0]);

        $this->assertSame(['flash' => null, 'isUser' => true, 'id_user' => 7], json_decode($this->get('/show.php', $login['cookies'][0])['body'], true));
    }
}
