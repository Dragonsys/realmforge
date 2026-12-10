<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin panel's sign-in: one admin password (a bcrypt hash in config/local.php, set by the installer or
 * scripts/set_admin_password.php). Failed attempts are rate-limited per client address.
 */
class AdminAuth
{
    private const WINDOW = 900;

    public function __construct(
        private Session $session,
        private array $config,
        private ?RateLimiter $limiter = null
    ) {}

    public function isConfigured(): bool
    {
        return (string)($this->config['security']['admin_password'] ?? '') !== '';
    }

    public function isAuthenticated(): bool
    {
        if ($this->session->get('admin_authenticated') !== true) {
            return false;
        }
        $lifetime = (int)($this->config['security']['admin_session_lifetime'] ?? 3600);
        if (time() - (int)$this->session->get('admin_login_time', 0) > $lifetime) {
            $this->logout();
            return false;
        }
        return true;
    }

    /** True while this client may try another password. */
    public function mayTry(string $client): bool
    {
        return $this->limiter === null
            || $this->limiter->allowed('admin-login:' . $client, $this->maxAttempts(), self::WINDOW);
    }

    /**
     * Check the password and sign in.
     * @return string ok, wrong or throttled
     */
    public function attempt(string $password, string $client): string
    {
        if (!$this->mayTry($client)) {
            return 'throttled';
        }
        if (!$this->verifyPassword($password)) {
            $this->limiter?->hit('admin-login:' . $client, self::WINDOW);
            return 'wrong';
        }
        $this->limiter?->clear('admin-login:' . $client);
        $this->signIn();
        return 'ok';
    }

    public function verifyPassword(string $password): bool
    {
        return $this->isConfigured() && $password !== ''
            && password_verify($password, (string)$this->config['security']['admin_password']);
    }

    public function signIn(): void
    {
        $this->session->regenerate();
        $this->session->set('admin_authenticated', true);
        $this->session->set('admin_login_time', time());
    }

    public function logout(): void
    {
        $this->session->remove('admin_authenticated');
        $this->session->remove('admin_login_time');
        $this->session->regenerate();
    }

    private function maxAttempts(): int
    {
        return max(1, (int)($this->config['security']['admin_login_attempts'] ?? 5));
    }
}
