<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * One move of a module on the host (ModuleHost::play()): what the move may read and do while the player's game is
 * locked. Everything it does is saved in the move's one transaction, or none of it is.
 */
interface Play
{
    /** The kind of move, as the module named it (`slots`, `ticket`). */
    public function kind(): string;

    /** What the player put up, already checked against the ruleset's cap; 0 when the move has no stake. */
    public function stake(): int;

    /**
     * The resource the ruleset names for the module (its `modules` entry).
     * @throws ModuleError when the ruleset names none
     */
    public function resource(): string;

    /** The player's balance of a resource now, with what the move has settled so far: the stake's resource by default. Read only. */
    public function balance(?string $resource = null): int;

    /** The game's dice, so a test can pass fixed ones. */
    public function random(): Random;

    /**
     * What the module kept for this player in this round (name => value); empty at first.
     * @return array<string,mixed>
     */
    public function state(): array;

    /**
     * Keep values for the player's next move: each given name is stored (a `null` value forgets it), the others stay.
     * Names are lower-case letters, digits and `_`, starting with a letter, up to 64; a value is plain data.
     * @param array<string,mixed> $values
     */
    public function keep(array $values): void;

    /**
     * The one way to pay or take: the net change of the stake's resource (above 0 pays the player, below 0 takes).
     * Refused with `not_enough` when it would take the player below nothing. A notice with an `event` is posted as news
     * (`news.module.<name>.<event>`; `params`, and `public` for the public feed), with `net`, `stake`, `kind` and
     * `resource` added to the params.
     * @param array<string,mixed> $notice `event` (string), `params` (array) and `public` (bool)
     * @throws GameError not_enough
     */
    public function settle(int $net, array $notice = []): void;

    /**
     * Pay into a round pool from the player (a positive amount) or out of it to the player (a negative one), in the
     * pool's own resource, never below empty on either side. Only for a pool the ruleset's `allow` names as `pool.<key>`.
     * @return int what the pool holds afterwards
     * @throws GameError module_not_allowed, not_enough (the player has too little), pool_short (the pool has too little)
     */
    public function pool(string $key, int $amount): int;
}
