<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The RoundHooks a family answers while it has no round modifiers, goals or seasons: none are chosen, and a round started with one is
 * refused with `bad_round_modifiers`, `bad_round_goal` or `bad_round_season`. The using class says in gameName() how its refusals
 * name the game ("a Saga game").
 */
trait NoRoundExtras
{
    /** How the refusals name the game, with its article: "a Saga game". */
    abstract private function gameName(): string;

    public function chooseModifiers(array $keys): array
    {
        if ($keys !== []) {
            throw new GameError('bad_round_modifiers', ['detail' => $this->gameName() . ' has no round modifiers']);
        }
        return [];
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        throw new GameError('bad_round_goal', ['detail' => $this->gameName() . ' has no round goals']);
    }

    public function chooseSeason(string $key): array
    {
        throw new GameError('bad_round_season', ['detail' => $this->gameName() . ' has no seasons']);
    }
}
