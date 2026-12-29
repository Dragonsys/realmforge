<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\RoundHooks;

/**
 * What the Orders family does at the fixed points of a round's life (the core's RoundHooks): the round's map is made and its first
 * turn opened when it starts, the final standings and the Hall of Fame are cut from the sides, and the play data is cleared when
 * the round ends. Round modifiers, goals and seasons are not part of the family yet, so a round started with one is refused.
 */
final class RoundRules implements RoundHooks
{
    public function __construct(
        private GameMap $map,
        private TurnService $turns,
        private SideStore $sides,
        private SideScorer $scorer,
        private int $hallOfFameSize = 10,
    ) {}

    public function chooseModifiers(array $keys): array
    {
        if ($keys !== []) {
            throw new GameError('bad_round_modifiers', ['detail' => 'an Orders game has no round modifiers']);
        }
        return [];
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        throw new GameError('bad_round_goal', ['detail' => 'an Orders game has no round goals']);
    }

    public function chooseSeason(string $key): array
    {
        throw new GameError('bad_round_season', ['detail' => 'an Orders game has no seasons']);
    }

    /** The round's map, with the first turn open. Called in the transaction that starts the round. */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->map->roundStarted($roundId);
        $this->turns->openFirst($roundId, $now);
    }

    public function finalStandings(Database $db, int $roundId): array
    {
        $this->scorer->beforeResults($roundId); // a round that ends before its first settlement has not been scored since the sides joined
        return array_map(static fn(array $s): array => ['subject_id' => $s['side_id'], 'name' => $s['name'], 'player' => $s['username'],
            'score' => $s['score'], 'rank' => $s['rank'], 'details' => ['units' => $s['units']]
                + ($s['status'] === 'active' ? [] : ['status' => $s['status']])], $this->sides->standings($db, $roundId));
    }

    public function hallOfFame(Database $db, int $roundId): array
    {
        $out = [];
        foreach (array_slice($this->finalStandings($db, $roundId), 0, $this->hallOfFameSize) as $s) {
            $out[] = ['category' => 'side', 'name' => $s['name'], 'player' => $s['player'], 'value' => $s['score'], 'details' => $s['details'], 'rank' => $s['rank']];
        }
        return $out;
    }

    public function inPlay(Database $db, int $roundId): int
    {
        return $this->sides->inPlay($db, $roundId);
    }

    public function roundPurge(Database $db, int $roundId): void
    {
        $this->sides->purge($db, $roundId);
    }
}
