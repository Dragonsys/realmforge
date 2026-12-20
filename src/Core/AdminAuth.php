<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin's sign-in (docs/CORE_SPEC.md#admin-sign-in). There are two ways in:
 *
 * - The server password, kept as a hash in config/local.php (set by the installer or scripts/set_admin_password.php). It
 *   always works and signs in as a full administrator who is no player.
 * - A player with an admin role (users.admin_role) who is signed in to the game types their own password again. The admin
 *   session then holds the player's id and session version, and every request asks the database again: the role taken away
 *   or changed, a ban, a lock, a password reset, "sign out everywhere", or the player signing out of the game ends it.
 *
 * Failed passwords, of either kind, are counted together per client address. The admin session ends after
 * security.admin_session_lifetime seconds, as it always did.
 */
class AdminAuth
{
    /** Failed tries are counted over 15 minutes. */
    private const WINDOW = 900;

    private const FLAG = 'admin_authenticated';
    private const SINCE = 'admin_login_time';
    /** The player id and session version of a player admin's session (PlayerAuth::signOut() removes them). */
    public const USER = 'admin_user_id';
    public const VERSION = 'admin_player_version';

    /** The account lookup of this request, as [session id and version, account]: a request asks the database once. @var array{0:string, 1:?array{user_id:int, username:string, role:string}}|null */
    private ?array $checked = null;

    public function __construct(
        private Session $session,
        private array $config,
        private ?RateLimiter $limiter = null,
        private ?PlayerAuth $playerAuth = null,
        private ?Players $players = null,
    ) {}

    public function isConfigured(): bool
    {
        return $this->hash() !== '';
    }

    /** True while an admin is signed in, by either way; a sign-in older than the session lifetime ends here. */
    public function isAuthenticated(): bool
    {
        return $this->identity() !== null;
    }

    /**
     * Who is signed in to the admin panel. A player is asked of the database again on every request (the lookup is made once per request), so a change to the
     * account shows at the next one. `user_id` and `name` are null for the server password, whose role is `admin`.
     * @return array{user_id:?int, name:?string, role:string}|null
     */
    public function identity(): ?array
    {
        $server = $this->session->get(self::FLAG) === true;
        $user = $this->session->get(self::USER);
        if (!$server && !is_int($user)) {
            return null;
        }
        $lifetime = (int)($this->config['security']['admin_session_lifetime'] ?? 3600);
        if (time() - (int)$this->session->get(self::SINCE, 0) > $lifetime) {
            $this->logout();
            return null;
        }
        if ($server) {
            return ['user_id' => null, 'name' => null, 'role' => AdminRoles::ADMIN];
        }
        $version = $this->session->get(self::VERSION, -1);
        $key = $user . ':' . (is_int($version) ? $version : -1);
        if ($this->checked === null || $this->checked[0] !== $key) {
            $this->checked = [$key, $this->players !== null && $this->playerAuth !== null && $this->playerAuth->id() === $user
                ? $this->players->adminAccount($user, is_int($version) ? $version : -1) : null];
        }
        $account = $this->checked[1];
        if ($account === null) {
            $this->forget();
            return null;
        }
        return ['user_id' => $account['user_id'], 'name' => $account['username'], 'role' => $account['role']];
    }

    /** The signed-in admin's role (`admin` for the server password), or null when nobody is signed in. */
    public function role(): ?string
    {
        return $this->identity()['role'] ?? null;
    }

    /** The signed-in player admin's account id; null for the server password and when nobody is signed in. */
    public function userId(): ?int
    {
        return $this->identity()['user_id'] ?? null;
    }

    /** True when the server password is what signed in. */
    public function isServerPassword(): bool
    {
        $identity = $this->identity();
        return $identity !== null && $identity['user_id'] === null;
    }

    /** Who is signed in as a person reads it: "server password", or "Ann (Moderator)"; null when nobody is. */
    public function describe(): ?string
    {
        $identity = $this->identity();
        if ($identity === null) {
            return null;
        }
        return $identity['user_id'] === null ? 'server password' : $identity['name'] . ' (' . AdminRoles::label($identity['role']) . ')';
    }

    /** True when the signed-in admin's role may open the admin path (see AdminRoles::PAGES). */
    public function canOpen(string $path): bool
    {
        return AdminRoles::allows($this->role(), $path);
    }

    /**
     * The player who may sign in as an admin now: the player signed in to the game, when they hold a role.
     * @return array{user_id:int, name:string, role:string}|null
     */
    public function candidate(): ?array
    {
        $me = $this->playerAuth?->player();
        $role = $me === null ? null : $this->players?->adminRole($me['user_id']);
        return $me === null || $role === null ? null : ['user_id' => $me['user_id'], 'name' => $me['username'], 'role' => $role];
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

    /**
     * A player admin's sign-in: the player is signed in to the game, holds a role and types their own password again. A wrong
     * password counts as a failed try, together with the server password's.
     * @return string ok, wrong, throttled, no_player (not signed in to the game) or no_role (the player is no admin)
     */
    public function attemptAsPlayer(string $password, string $client): string
    {
        if (!$this->mayTry($client)) {
            return 'throttled';
        }
        if ($this->playerAuth === null || $this->players === null || $this->playerAuth->id() === null) {
            return 'no_player';
        }
        $candidate = $this->candidate();
        if ($candidate === null) {
            return 'no_role';
        }
        if (!$this->players->verifyPassword($candidate['user_id'], $password)) {
            $this->limiter?->hit(self::limitKey($client), self::WINDOW);
            return 'wrong';
        }
        $this->limiter?->clear(self::limitKey($client));
        $this->signInPlayer($candidate['user_id']);
        return 'ok';
    }

    public function verifyPassword(string $password): bool
    {
        return $password !== '' && $this->isConfigured() && password_verify($password, $this->hash());
    }

    /** Sign in with the server password: a full administrator. */
    public function signIn(): void
    {
        $this->session->regenerate();
        $this->forget();
        $this->session->set(self::FLAG, true);
        $this->session->set(self::SINCE, time());
    }

    /** Sign in as the player, who has been through the password check. */
    public function signInPlayer(int $userId): void
    {
        $this->session->regenerate();
        $this->forget();
        $this->session->set(self::USER, $userId);
        $this->session->set(self::VERSION, $this->players?->sessionVersion($userId) ?? 0);
        $this->session->set(self::SINCE, time());
    }

    public function logout(): void
    {
        $this->forget();
        $this->session->regenerate();
    }

    /** End the admin session without touching the session id. */
    private function forget(): void
    {
        $this->checked = null;
        $this->session->remove(self::FLAG);
        $this->session->remove(self::USER);
        $this->session->remove(self::VERSION);
        $this->session->remove(self::SINCE);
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
