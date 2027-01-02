<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\RoundHooks;

/**
 * What the Traders family does at the fixed points of a round's life (the core's RoundHooks): the round's universe is made when it
 * starts and cleared when it ends. There are no ships yet (they come with part 2 of phase 2), so there are no final standings, no Hall of
 * Fame and nobody in play. Round modifiers, goals and seasons are not part of the family yet, so a round started with one is refused.
 */
final class RoundRules implements RoundHooks
{
    public function __construct(private UniverseService $universe) {}

    public function chooseModifiers(array $keys): array
    {
        if ($keys !== []) {
            throw new GameError('bad_round_modifiers', ['detail' => 'a Traders game has no round modifiers']);
        }
        return [];
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        throw new GameError('bad_round_goal', ['detail' => 'a Traders game has no round goals']);
    }

    public function chooseSeason(string $key): array
    {
        throw new GameError('bad_round_season', ['detail' => 'a Traders game has no seasons']);
    }

    /** The round's universe, made in the transaction that starts the round: a round never runs without one. */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->universe->map->roundStarted($roundId);
    }

    public function finalStandings(Database $db, int $roundId): array
    {
        return [];
    }

    public function hallOfFame(Database $db, int $roundId): array
    {
        return [];
    }

    public function inPlay(Database $db, int $roundId): int
    {
        return 0;
    }

    public function roundPurge(Database $db, int $roundId): void
    {
        $this->universe->purge($roundId);
    }
}
