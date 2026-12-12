<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin's sign-in (docs/CORE_SPEC.md#admin-sign-in). The server has one admin password, kept as a hash in
 * config/local.php (set by the installer or scripts/set_admin_password.php). Failed tries are limited per client
 * address.
 */
class AdminAuth
{
    /** Failed tries are counted over 15 minutes. */
    private const WINDOW = 900;

    private const FLAG = 'admin_authenticated';
    private const SINCE = 'admin_login_time';

    public function __construct(
        private Session $session,
        private array $config,
        private ?RateLimiter $limiter = null
    ) {}

    public function isConfigured(): bool
    {
        return $this->hash() !== '';
    }

    /** True while the admin is signed in; a sign-in older than the session lifetime ends here. */
    public function isAuthenticated(): bool
    {
        if ($this->session->get(self::FLAG) !== true) {
            return false;
        }
        $lifetime = (int)($this->config['security']['admin_session_lifetime'] ?? 3600);
        $age = time() - (int)$this->session->get(self::SINCE, 0);
        if ($age <= $lifetime) {
            return true;
        }
        $this->logout();
        return false;
    }

    /** True unless this client has used up its failed tries. */
    public function mayTry(string $client): bool
    {
        if ($this->limiter === null) {
            return true;
        }
        return $this->limiter->allowed(self::limitKey($client), $this->allowedFailures(), self::WINDOW);
    }

    /** @return string ok, wrong or throttled */
    public function attempt(string $password, string $client): string
    {
        if (!$this->mayTry($client)) {
            return 'throttled';
        }
        if ($this->verifyPassword($password)) {
            $this->limiter?->clear(self::limitKey($client));
            $this->signIn();
            return 'ok';
        }
        $this->limiter?->hit(self::limitKey($client), self::WINDOW);
        return 'wrong';
    }

    public function verifyPassword(string $password): bool
    {
        return $password !== '' && $this->isConfigured() && password_verify($password, $this->hash());
    }

    public function signIn(): void
    {
        $this->session->regenerate();
        $this->session->set(self::FLAG, true);
        $this->session->set(self::SINCE, time());
    }

    public function logout(): void
    {
        $this->session->remove(self::FLAG);
        $this->session->remove(self::SINCE);
        $this->session->regenerate();
    }

    private function hash(): string
    {
        return (string)($this->config['security']['admin_password'] ?? '');
    }

    private function allowedFailures(): int
    {
        return max(1, (int)($this->config['security']['admin_login_attempts'] ?? 5));
    }

    private static function limitKey(string $client): string
    {
        return 'admin-login:' . $client;
    }
}
