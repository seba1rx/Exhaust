<?php declare(strict_types=1);

namespace Exhaust\Session;

use Exhaust\Contracts\ReleasableSessionBlueprint;
use Seba1rx\SessionAdmin\SessionAdmin;

/**
 * SessionAdmin subclass pre-configured for the Exhaust framework.
 *
 * $appIsSpa defaults to true in the base class — correct for the SPA-first
 * architecture of Exhaust. Extend this class in the consuming app if you need
 * to inject a tab handler (seba1rx/tabmanager) or a custom session store.
 *
 * The session can be released (read-only routes) and reopened; see
 * ReleasableSessionBlueprint. Release it after activateSession(), so the
 * timestamps written there are saved.
 */
final class ExhaustSessionAdmin extends SessionAdmin implements ReleasableSessionBlueprint
{
    /**
     * Id of the released session, null while it is not released
     * @var string|null
     */
    private ?string $releasedId = null;

    /**
     * Hash of $_SESSION when it was released
     * @var string
     */
    private string $releasedFingerprint = '';

    /**
     * @param array{sessionLifetime?: int} $conf
     */
    public function __construct(array $conf = [])
    {
        if (isset($conf['sessionLifetime'])) {
            $this->sessionLifetime = $conf['sessionLifetime'];
        }
    }

    /**
     * {@inheritDoc}
     */
    public function release(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $this->releasedId = session_id();
        $this->releasedFingerprint = self::fingerprint();
        session_write_close();
    }

    /**
     * {@inheritDoc}
     */
    public function reopen(): void
    {
        if ($this->releasedId === null) {
            return;
        }

        // session_start() refuses to run once output started
        if (headers_sent($file, $line)) {
            throw new SessionReopenException("The session can not be reopened: output already started at {$file}:{$line}. Buffer the output (ob_start()) or reopen the session before writing it");
        }

        session_id($this->releasedId);
        // cookies stay on: a logout/login after release must send the new id (header() replaces
        // the earlier Set-Cookie of the same name); cache headers were already sent by the first start
        if (!session_start(['cache_limiter' => ''])) {
            throw new SessionReopenException('The session can not be reopened: session_start() failed');
        }
        $this->releasedId = null;
    }

    /**
     * {@inheritDoc}
     */
    public function write(callable $callback): mixed
    {
        $wasReleased = $this->isReleased();
        $this->reopen();
        try {
            return $callback();
        } finally {
            if ($wasReleased) {
                $this->release();
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function isReleased(): bool
    {
        return $this->releasedId !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function modifiedWhileReleased(): bool
    {
        return $this->isReleased() && self::fingerprint() !== $this->releasedFingerprint;
    }

    /**
     * Marks the session as authenticated, reopening it first when it was released.
     *
     * @param mixed $id_user any scalar identifier
     * @return void the session belongs to the user and has a new id
     * @throws SessionReopenException when a released session can not be reopened
     */
    public function createUserSession(mixed $id_user): void
    {
        $this->reopen();
        parent::createUserSession($id_user);
    }

    /**
     * Wipes the session, reopening it first when it was released.
     *
     * @return void the session is destroyed and a guest session starts
     * @throws SessionReopenException when a released session can not be reopened
     */
    public function terminate(): void
    {
        $this->reopen();
        parent::terminate();
    }

    /**
     * Hashes the current session data.
     *
     * @return string
     */
    private static function fingerprint(): string
    {
        return hash('xxh128', serialize($_SESSION ?? []));
    }
}
