<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Database;
use RealmForge\Core\NoRoundExtras;
use RealmForge\Core\RoundHooks;

/**
 * What the Traders family does at the fixed points of a round's life (the core's RoundHooks): the round's universe is made when it starts,
 * the final standings and the Hall of Fame are cut from the ships, and the round's play data (ships, what they explored, and the universe)
 * is cleared when it ends. That is what a new round means here: it gets a universe of its own, and every captain signs up again with a
 * new ship in sector 1, while the accounts, the news and the results of the rounds before it stay. Round modifiers, goals and seasons are
 * not part of the family yet, so a round started with one is refused.
 */
final class RoundRules implements RoundHooks
{
    use NoRoundExtras;

    public function __construct(private UniverseService $universe, private ShipStore $ships, private int $hallOfFameSize = 10) {}

    private function gameName(): string
    {
        return 'a Traders game';
    }

    /** The round's universe, made in the transaction that starts the round: a round never runs without one. */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->universe->map->roundStarted($roundId);
    }

    public function finalStandings(Database $db, int $roundId): array
    {
        return array_map(static fn(array $s): array => ['subject_id' => $s['ship_id'], 'name' => $s['name'], 'player' => $s['username'],
            'score' => $s['score'], 'rank' => $s['rank'], 'details' => ['turns_used' => $s['turns_used']]], $this->ships->standings($roundId));
    }

    public function hallOfFame(Database $db, int $roundId): array
    {
        return array_map(static fn(array $s): array => ['category' => 'ship', 'name' => $s['name'], 'player' => $s['player'], 'value' => $s['score'],
            'details' => $s['details'], 'rank' => $s['rank']], array_slice($this->finalStandings($db, $roundId), 0, $this->hallOfFameSize));
    }

    /** Every ship of the round is in play: nothing destroys one yet. */
    public function inPlay(Database $db, int $roundId): int
    {
        return $this->ships->count($roundId);
    }

    public function roundPurge(Database $db, int $roundId): void
    {
        $this->ships->purge($roundId);
        $this->universe->purge($roundId);
    }
}
