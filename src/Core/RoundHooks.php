<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a game family does at the fixed points of a round's life. Each runs inside the core's transaction, so a round
 * starts or ends whole or not at all.
 */
interface RoundHooks
{
    /**
     * The choice of round modifiers a round is about to start with, checked as a whole: the keys, each once, in the
     * order they apply in. Called inside the start's transaction before the round exists.
     * @param list<string> $keys
     * @return list<string>
     * @throws GameError bad_round_modifiers (params `why`)
     */
    public function chooseModifiers(array $keys): array;

    /**
     * A goal a round is about to start with, checked: a first-to goal needs a target (the number given or the goal's
     * default). Called inside the start's transaction before the round exists.
     * @return array{key:string, measure:string, kind:string, target:?int}
     * @throws GameError bad_round_goal (params `detail`)
     */
    public function chooseGoal(string $key, mixed $target): array;

    /**
     * A season a round is about to start with, checked as a whole (its modifiers and goal too): what the round gets, the
     * season's modifiers and goal in place of the admin's own choices. Called before the round exists.
     * @return array{key:string, name:string, days:?int, modifiers:list<string>,
     *     goal:?array{key:string, measure:string, kind:string, target:?int}, tournament:bool, signup_hours:int}
     * @throws GameError bad_round_season (params `detail`), bad_round_modifiers, bad_round_goal
     */
    public function chooseSeason(string $key): array;

    /** Set up a new round's own tables. */
    public function roundStarted(Database $db, int $roundId, int $now): void;

    /**
     * Every subject's final place, best first; the core stores it as the round's archive. A family that lets subjects tie gives each its
     * `rank` (subjects that are level share one, and the next place is skipped: 1, 1, 3); without it a subject's place is its position.
     * When the first two share rank 1 and nobody was declared the winner, the round's news says first place was shared.
     * @return list<array{subject_id:int, name:string, player:?string, score:int, details:array<string,mixed>, rank?:int}>
     */
    public function finalStandings(Database $db, int $roundId): array;

    /**
     * The round's honours, by category (empire, alliance, honour.<key>, ...), each category best first. An honour may carry its `rank`
     * where subjects tie; without it the place is its position in its category.
     * @return list<array{category:string, name:string, player:?string, value:int, details:array<string,mixed>, rank?:int}>
     */
    public function hallOfFame(Database $db, int $roundId): array;

    /**
     * How many owners (empires, characters) of the round are still in play: not fallen, not out. A round's rules for
     * "N or fewer remain" read this.
     */
    public function inPlay(Database $db, int $roundId): int;

    /** Clear the round's play data once its results are stored. */
    public function roundPurge(Database $db, int $roundId): void;
}
