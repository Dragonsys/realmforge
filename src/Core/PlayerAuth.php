<?php

declare(strict_types=1);

namespace Realmforge\Core;

use Realmforge\Engine\Players;

/**
 * Which player this browser is signed in as. Signing in gives the session a new id; failed sign-ins and sign-ups are
 * rate-limited per client address.
 */
class PlayerAuth
{
    private const KEY = 'player_id';
    private const WINDOW = 900;

    /** @var array{user_id:int, username:string}|null|false false until looked up */
    private array|null|false $player = false;

    public function __construct(private Session $session, private Players $players, private ?RateLimiter $limiter = null) {}

    /** @return array{user_id:int, username:string}|null the signed-in player (null when signed out or banned) */
    public function player(): ?array
    {
        if ($this->player === false) {
            $id = $this->session->get(self::KEY);
            $this->player = is_int($id) ? $this->players->find($id) : null;
        }
        return $this->player;
    }

    public function id(): ?int
    {
        return $this->player()['user_id'] ?? null;
    }

    /** @return string ok, wrong or throttled */
    public function attempt(string $login, string $password, string $client, int $maxAttempts = 10): string
    {
        $bucket = 'player-login:' . $client;
        if ($this->limiter !== null && !$this->limiter->allowed($bucket, $maxAttempts, self::WINDOW)) {
            return 'throttled';
        }
        $id = $this->players->authenticate($login, $password);
        if ($id === null) {
            $this->limiter?->hit($bucket, self::WINDOW);
            return 'wrong';
        }
        $this->limiter?->clear($bucket);
        $this->signIn($id);
        return 'ok';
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
        $this->player = false;
    }

    public function signOut(): void
    {
        $this->session->remove(self::KEY);
        $this->session->regenerate();
        $this->player = null;
    }
}
