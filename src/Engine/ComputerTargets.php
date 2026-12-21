<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\GameError;

/**
 * Whether people may attack and cast ops on computer players (the admin's `attackable` setting). With it off, a computer player's
 * empire is left out of every target list a person sees and the attack and op services refuse it; computer players still act
 * on one another and on people as they like, and the setting changes nothing for them.
 */
final class ComputerTargets
{
    public function __construct(private ComputerPlayers $computers) {}

    /** True when a player who is a person may not act on the target's player: it is a computer player's and attacks on them are off. */
    public function shields(int $actorUserId, int $targetUserId): bool
    {
        return !$this->computers->settings()->get()['attackable'] && $this->computers->isComputer($targetUserId)
            && !$this->computers->isComputer($actorUserId);
    }

    /**
     * @throws GameError no_target
     */
    public function check(Empire $actor, Empire $target): void
    {
        if ($this->shields($actor->userId, $target->userId)) {
            throw new GameError('no_target', ['name' => $target->name]);
        }
    }
}
