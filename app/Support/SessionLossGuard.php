<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Session\ExistenceAwareInterface;
use RuntimeException;
use SessionHandlerInterface;

/**
 * The session handler of a web request (KeepEndedSessionEnded). It notes
 * whether the store held the browser's session when StartSession loaded it
 * (loadedId(): App\Http\Middleware\StartSession and BrowserSession read it), and does
 * not write that session back once the store no longer holds it: a cache
 * store (Redis) would store it again, a sign-in or a guest session a login
 * ended included.
 */
final class SessionLossGuard implements ExistenceAwareInterface, SessionHandlerInterface
{
    /** Whether StartSession loaded the session through this handler yet. */
    private bool $loadedOnce = false;

    /** The session the store held when the request loaded it; null for one the request opened. */
    private ?string $loaded = null;

    /** Whether a write of a lost session was left out. */
    private bool $withheld = false;

    public function __construct(private readonly SessionHandlerInterface $handler) {}

    /**
     * The id of the session the store held when StartSession loaded it;
     * null for a session the request opened (none sent, or one the store
     * did not hold).
     */
    public function loadedId(): ?string
    {
        return $this->loaded;
    }

    /**
     * Whether $id is the session this request loaded and the store no
     * longer holds it: signed out in another tab, expired or evicted. A
     * session the request opened or replaced itself never counts.
     */
    public function lost(string $id): bool
    {
        if ($this->loaded === null || $this->loaded !== $id) {
            return false;
        }

        return ! $this->validateId($id);
    }

    /**
     * Whether this request left out the write of a lost session.
     */
    public function withheld(): bool
    {
        return $this->withheld;
    }

    public function read(string $id): string|false
    {
        $data = $this->handler->read($id);

        if (! $this->loadedOnce) {
            $this->loadedOnce = true;
            $this->loaded = is_string($data) && $data !== '' ? $id : null;
        }

        return $data;
    }

    public function write(string $id, string $data): bool
    {
        if ($this->lost($id)) {
            $this->withheld = true;

            return true;
        }

        return $this->handler->write($id, $data);
    }

    public function open(string $path, string $name): bool
    {
        return $this->handler->open($path, $name);
    }

    public function close(): bool
    {
        return $this->handler->close();
    }

    public function destroy(string $id): bool
    {
        return $this->handler->destroy($id);
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->handler->gc($max_lifetime);
    }

    /**
     * PHP 8.6 warns about a session handler without create_sid() and
     * validateId(), which Laravel turns into an error page. This one has the
     * body of Laravel's own handlers.
     */
    public function create_sid(): string
    {
        return session_create_id() ?: throw new RuntimeException('Unable to create a session ID.');
    }

    /**
     * Whether the store holds this session now.
     *
     * @param  string  $id
     */
    public function validateId($id): bool
    {
        $data = $this->handler->read($id);

        return is_string($data) && $data !== '';
    }

    /**
     * @param  bool  $value
     */
    public function setExists($value): SessionHandlerInterface
    {
        if ($this->handler instanceof ExistenceAwareInterface) {
            $this->handler->setExists($value);
        }

        return $this;
    }
}
