<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\RoundHooks;

/**
 * What the Saga family does at the fixed points of a round's life (the core's RoundHooks): the final standings and the Hall of Fame are
 * cut from the characters, and the play data is cleared when the round ends. A round has no set-up of its own (a character brings its
 * own tables' rows with it), and round modifiers, goals and seasons are not part of the family yet, so a round started with one is refused.
 */
final class RoundRules implements RoundHooks
{
    public function __construct(private CharacterStore $characters, private int $hallOfFameSize = 10) {}

    public function chooseModifiers(array $keys): array
    {
        if ($keys !== []) {
            throw new GameError('bad_round_modifiers', ['detail' => 'a Saga game has no round modifiers']);
        }
        return [];
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        throw new GameError('bad_round_goal', ['detail' => 'a Saga game has no round goals']);
    }

    public function chooseSeason(string $key): array
    {
        throw new GameError('bad_round_season', ['detail' => 'a Saga game has no seasons']);
    }

    public function roundStarted(Database $db, int $roundId, int $now): void {}

    public function finalStandings(Database $db, int $roundId): array
    {
        return array_map(static fn(array $s): array => ['subject_id' => $s['character_id'], 'name' => $s['name'], 'player' => $s['username'],
            'score' => $s['score'], 'rank' => $s['rank'], 'details' => ['level' => $s['level']]], $this->characters->standings($db, $roundId));
    }

    public function hallOfFame(Database $db, int $roundId): array
    {
        $out = [];
        foreach (array_slice($this->finalStandings($db, $roundId), 0, $this->hallOfFameSize) as $s) {
            $out[] = ['category' => 'character', 'name' => $s['name'], 'player' => $s['player'], 'value' => $s['score'], 'details' => $s['details'], 'rank' => $s['rank']];
        }
        return $out;
    }

    /** Every character of the round is in play: one that has fallen comes back with the next new day. */
    public function inPlay(Database $db, int $roundId): int
    {
        return (int)$db->fetchValue('SELECT COUNT(*) FROM saga_characters WHERE round_id = :r', ['r' => $roundId]);
    }

    public function roundPurge(Database $db, int $roundId): void
    {
        $this->characters->purge($db, $roundId);
    }
}
