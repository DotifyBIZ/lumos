<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/**
 * The PHP session, started only for the admin, the API sign-in flows and the
 * installer: visitors of the public site get no cookie. Session files live in
 * storage/sessions, which nobody else on a shared host can read. The cookie is
 * HttpOnly, SameSite=Lax and Secure on HTTPS; the id changes at sign-in and
 * every five minutes.
 */
final class Session
{
    private const ROTATE_AFTER = 300;

    private bool $started = false;

    public function __construct(
        private readonly string $savePath,
        private readonly bool $secure,
        private readonly string $basePath,
        private readonly int $idleSeconds = 7200,
    ) {
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }
        if (!is_dir($this->savePath)) {
            mkdir($this->savePath, 0700, true);
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', (string) $this->idleSeconds);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_save_path($this->savePath);
        session_name($this->cookieName());
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_cache_limiter('nocache');
        session_start();
        $this->started = true;

        $now = time();
        $lastSeen = $_SESSION['_seen'] ?? null;
        if (is_int($lastSeen) && $now - $lastSeen > $this->idleSeconds) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['_seen'] = $now;

        $rotated = $_SESSION['_rotated'] ?? 0;
        if (!is_int($rotated) || $now - $rotated > self::ROTATE_AFTER) {
            $this->regenerate();
        }
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->started ? ($_SESSION[$key] ?? $default) : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        if ($this->started) {
            unset($_SESSION[$key]);
        }
    }

    /** Reads a value and removes it, for one-time values such as a WebAuthn challenge. */
    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->remove($key);

        return $value;
    }

    /** A new id for the same session: at sign-in, at step-up and every few minutes. */
    public function regenerate(): void
    {
        $this->start();
        session_regenerate_id(true);
        $_SESSION['_rotated'] = time();
    }

    public function id(): string
    {
        return $this->started ? (string) session_id() : '';
    }

    public function destroy(): void
    {
        if (!$this->started) {
            return;
        }
        $_SESSION = [];
        session_destroy();
        setcookie($this->cookieName(), '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $this->started = false;
    }

    public function flash(string $type, string $message): void
    {
        $flashes = $this->get('_flash', []);
        $flashes = is_array($flashes) ? $flashes : [];
        $flashes[] = ['type' => $type, 'message' => $message];
        $this->set('_flash', $flashes);
    }

    /** @return list<array{type: string, message: string}> */
    public function pullFlashes(): array
    {
        $flashes = $this->pull('_flash', []);
        if (!is_array($flashes)) {
            return [];
        }
        $clean = [];
        foreach ($flashes as $flash) {
            if (is_array($flash) && is_string($flash['type'] ?? null) && is_string($flash['message'] ?? null)) {
                $clean[] = ['type' => $flash['type'], 'message' => $flash['message']];
            }
        }

        return $clean;
    }

    /**
     * One name per installation, so two Lumos sites in folders of one host do
     * not share a cookie. "__Host-" binds the cookie to this exact host over HTTPS.
     */
    public function cookieName(): string
    {
        $suffix = substr(hash('sha256', $this->basePath), 0, 8);

        return ($this->secure ? '__Host-lumos-' : 'lumos-') . $suffix;
    }
}
