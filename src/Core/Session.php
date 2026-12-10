<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The PHP session, started on first use with safe cookie settings: Secure, HttpOnly and SameSite=Lax.
 *
 * Browsers keep Secure cookies only from HTTPS sites (and from http://localhost). A server reached over plain HTTP
 * on another address, such as a test site on a home network, can opt out with security.allow_http_sessions (or
 * ALLOW_HTTP_SESSIONS=1): then the cookie drops the Secure flag on plain-HTTP requests only. Never on a public server.
 */
class Session
{
    public const COOKIE = 'realmforge_session';

    public function __construct(private bool $allowHttp = false) {}

    /** Build from the settings (security.allow_http_sessions). */
    public static function fromConfig(array $config): self
    {
        return new self((bool)($config['security']['allow_http_sessions'] ?? false));
    }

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
        // Secure unless the admin opted in to plain-HTTP sessions (cookieParams; tested in CoreUnitTest).
        session_set_cookie_params(self::cookieParams($this->allowHttp, self::isHttps())); // NOSONAR php:S2092
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    /** @return array{lifetime:int, path:string, secure:bool, httponly:bool, samesite:string} */
    public static function cookieParams(bool $allowHttp, bool $https): array
    {
        $params = ['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];
        if ($allowHttp && !$https) {
            // The admin's explicit opt-out for a plain-HTTP site (see the class comment); HTTPS requests stay Secure.
            // Opt-in, off by default, documented as never for public servers.
            $params['secure'] = false;
        }
        return $params;
    }

    public static function isHttps(): bool
    {
        $https = (string)($_SERVER['HTTPS'] ?? '');
        return ($https !== '' && strtolower($https) !== 'off')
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
