<?php

declare(strict_types=1);

namespace RealmForge\Core;


/**
 * Which player this browser is signed in as. Signing in gives the session a new id; failed sign-ins and sign-ups are
 * rate-limited per client address. A session carries the account's session version from the time of sign-in, so an admin's
 * "sign out everywhere" or a password reset (which raise it) ends the session at its next request, as a ban or a lock does.
 * Signing out also ends the player's admin session, if they have one.
 */
class PlayerAuth
{
    private const KEY = 'player_id';
    private const VERSION_KEY = 'player_version';
    private const WINDOW = 900;

    /** @var array{user_id:int, username:string}|null|false false until looked up */
    private array|null|false $player = false;

    /** When the last attempt() was refused as `locked`: the time the lock ends. */
    private ?int $lockedUntil = null;

    public function __construct(private Session $session, private Players $players, private ?RateLimiter $limiter = null) {}

    /** @return array{user_id:int, username:string}|null the signed-in player (null when signed out, banned, locked or signed out everywhere) */
    public function player(): ?array
    {
        if ($this->player === false) {
            $id = $this->session->get(self::KEY);
            $version = $this->session->get(self::VERSION_KEY, 0);
            $this->player = is_int($id) ? $this->players->find($id, is_int($version) ? $version : 0) : null;
        }
        return $this->player;
    }

    public function id(): ?int
    {
        return $this->player()['user_id'] ?? null;
    }

    /** @return string ok, wrong, locked (the password was right; see lockedUntil()) or throttled */
    public function attempt(string $login, string $password, string $client, int $maxAttempts = 10): string
    {
        $bucket = 'player-login:' . $client;
        if ($this->limiter !== null && !$this->limiter->allowed($bucket, $maxAttempts, self::WINDOW)) {
            return 'throttled';
        }
        $this->lockedUntil = null;
        try {
            $id = $this->players->authenticate($login, $password);
        } catch (GameError $e) {
            if ($e->key !== 'account_locked') {
                throw $e;
            }
            $this->lockedUntil = (int)($e->params['until'] ?? 0);
            $this->limiter?->clear($bucket);
            return 'locked';
        }
        if ($id === null) {
            $this->limiter?->hit($bucket, self::WINDOW);
            return 'wrong';
        }
        $this->limiter?->clear($bucket);
        $this->signIn($id);
        return 'ok';
    }

    /** The time the account's lock ends, after an attempt() that came back `locked`. */
    public function lockedUntil(): ?int
    {
        return $this->lockedUntil;
    }

    /** True while this client may open another account (a few an hour). */
    public function maySignUp(string $client, int $perHour = 5): bool
    {
        return $this->limiter === null || $this->limiter->allowed('sign-up:' . $client, $perHour, 3600);
    }

    public function countSignUp(string $client): void
    {
        $this->limiter?->hit('sign-up:' . $client, 3600);
    }

    public function signIn(int $userId): void
    {
        $this->session->regenerate();
        $this->session->set(self::KEY, $userId);
        $this->session->set(self::VERSION_KEY, $this->players->sessionVersion($userId));
        $this->player = false;
    }

    public function signOut(): void
    {
        $this->session->remove(self::KEY);
        $this->session->remove(self::VERSION_KEY);
        // a player admin's admin session lives only as long as their game session (AdminAuth)
        $this->session->remove(AdminAuth::USER);
        $this->session->remove(AdminAuth::VERSION);
        $this->session->regenerate();
        $this->player = null;
    }
}
