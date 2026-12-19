<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The visitor's session (docs/CORE_SPEC.md#session). PHP's session is opened the first time a value is read or
 * written. Its cookie is HttpOnly, SameSite=Lax and Secure.
 *
 * A restore ends every session at once (SessionEpoch): a session started before it is emptied at its next request.
 *
 * Browsers keep Secure cookies only from HTTPS sites and http://localhost. A server reached over plain HTTP on another
 * address, such as a test site on a home network, can drop the Secure flag on plain-HTTP requests with
 * security.allow_http_sessions (or ALLOW_HTTP_SESSIONS=1). Never on a public server.
 */
class Session
{
    public const COOKIE = 'realmforge_session';

    private const FLASH = '_flash';

    /** @param ?string $epochDir the backups folder, where SessionEpoch keeps its mark; none: sessions are never ended that way */
    public function __construct(private bool $allowHttp = false, private ?string $epochDir = null) {}

    public static function fromConfig(array $config): self
    {
        return new self((bool)($config['security']['allow_http_sessions'] ?? false),
            BackupService::directory((array)($config['backups'] ?? [])));
    }

    /**
     * The session cookie's settings for this request.
     * @return array{lifetime:int, path:string, secure:bool, httponly:bool, samesite:string}
     */
    public static function cookieParams(bool $allowHttp, bool $https): array
    {
        return [
            'lifetime' => 0,
            'path' => '/',
            // Only the admin's documented opt-out, and only on a plain-HTTP request, goes without Secure.
            'secure' => $https || !$allowHttp,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * True when the request came over HTTPS, directly or through a proxy that says so.
     * @param ?array<string,mixed> $server the request's server variables ($_SERVER when null)
     */
    public static function isHttps(?array $server = null): bool
    {
        $server ??= $_SERVER;
        $direct = strtolower((string)($server['HTTPS'] ?? ''));
        $proxied = strtolower((string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return ($direct !== '' && $direct !== 'off') || $proxied === 'https';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data()[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data();
        $_SESSION[$key] = $value;
    }

    public function has(string $key): bool
    {
        return isset($this->data()[$key]);
    }

    public function remove(string $key): void
    {
        $this->data();
        unset($_SESSION[$key]);
    }

    /** Keep the data under a new session id. Call it at every sign-in and sign-out. */
    public function regenerate(): void
    {
        $this->data();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /** Leave a message for the next page. */
    public function flash(string $message, string $kind = 'ok'): void
    {
        $this->set(self::FLASH, ['message' => $message, 'kind' => $kind]);
    }

    /** @return array{message:string, kind:string}|null the message left by flash(); reading it removes it */
    public function takeFlash(): ?array
    {
        $flash = $this->get(self::FLASH);
        $this->remove(self::FLASH);
        return is_array($flash) ? $flash : null;
    }

    /** @return array<string,mixed> the session's values, opening the session first if needed */
    private function data(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (PHP_SAPI === 'cli') {
                // Scripts and tests: no cookies, so the values live in memory for this run.
                $_SESSION ??= [];
            } else {
                session_name(self::COOKIE);
                ini_set('session.use_strict_mode', '1');
                // Secure unless the admin opted in to plain-HTTP sessions (cookieParams, tested in CoreUnitTest).
                session_set_cookie_params(self::cookieParams($this->allowHttp, self::isHttps())); // NOSONAR php:S2092
                session_start();
                SessionEpoch::apply($_SESSION, SessionEpoch::current($this->epochDir));
            }
        }
        return $_SESSION;
    }
}
