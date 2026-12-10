<?php

declare(strict_types=1);

namespace Realmforge\Core;

/**
 * The PHP session, started on first use with safe cookie settings: HttpOnly, SameSite=Lax, and Secure when the
 * request came over HTTPS (directly or through a proxy such as Cloudflare that sets X-Forwarded-Proto).
 */
class Session
{
    public const COOKIE = 'realmforge_session';

    private function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            // Command-line runs and tests have no cookies: keep the data in memory only.
            $_SESSION ??= [];
            return;
        }
        session_name(self::COOKIE);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    public static function isHttps(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $_SESSION[$key] = $value;
    }

    public function has(string $key): bool
    {
        $this->start();
        return isset($_SESSION[$key]);
    }

    public function remove(string $key): void
    {
        $this->start();
        unset($_SESSION[$key]);
    }

    /** A new session id for the same data: call it whenever someone signs in. */
    public function regenerate(): void
    {
        $this->start();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /** Set a one-time message for the next page. */
    public function flash(string $message, string $kind = 'ok'): void
    {
        $this->set('_flash', ['message' => $message, 'kind' => $kind]);
    }

    /** @return array{message:string, kind:string}|null the message set by flash(), once */
    public function takeFlash(): ?array
    {
        $flash = $this->get('_flash');
        $this->remove('_flash');
        return is_array($flash) ? $flash : null;
    }
}
