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

    /** Set up a new round's own tables. */
    public function roundStarted(Database $db, int $roundId, int $now): void;

    /**
     * Every subject's final place, best first; the core stores it as the round's archive.
     * @return list<array{subject_id:int, name:string, player:?string, score:int, details:array<string,mixed>}>
     */
    public function finalStandings(Database $db, int $roundId): array;

    /**
     * The round's honours, by category (empire, alliance, honour.<key>, ...), each category best first.
     * @return list<array{category:string, name:string, player:?string, value:int, details:array<string,mixed>}>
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
