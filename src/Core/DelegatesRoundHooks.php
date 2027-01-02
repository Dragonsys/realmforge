<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The core's RoundHooks for a family's Game, which passes each of them on to its RoundRules (the using class's `rules` property, itself
 * a RoundHooks). The Game is what the core talks to, and the rules class is where the family's own work sits.
 */
trait DelegatesRoundHooks
{
    public function chooseModifiers(array $keys): array
    {
        return $this->rules->chooseModifiers($keys);
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        return $this->rules->chooseGoal($key, $target);
    }

    public function chooseSeason(string $key): array
    {
        return $this->rules->chooseSeason($key);
    }

    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->rules->roundStarted($db, $roundId, $now);
    }

    public function finalStandings(Database $db, int $roundId): array
    {
        return $this->rules->finalStandings($db, $roundId);
    }

    public function hallOfFame(Database $db, int $roundId): array
    {
        return $this->rules->hallOfFame($db, $roundId);
    }

    public function inPlay(Database $db, int $roundId): int
    {
        return $this->rules->inPlay($db, $roundId);
    }

    public function roundPurge(Database $db, int $roundId): void
    {
        $this->rules->roundPurge($db, $roundId);
    }
}
