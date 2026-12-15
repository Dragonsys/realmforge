<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

/**
 * Who is still playing in a round, and what day it is: the family's answer to "which owners are in play". Shared
 * features that hand something to every owner (offers, events) read it, so an owner that has fallen gets nothing.
 */
interface Roster
{
    /** The owner states: in play, or out of play (dead, or out as the ruleset words it). */
    public const ACTIVE = 'active';
    public const DEAD = 'dead';
    public const OUT = 'out';

    /** @return list<Owner> the round's owners still in play, oldest first */
    public function inPlay(int $roundId): array;

    /** @return ?string an owner's state (ACTIVE, DEAD or OUT), or null when the family has no such owner */
    public function state(Owner $owner): ?string;

    /** The round's day number, 1 on the day it starts: UTC days, or in-game days in a game with a calendar. */
    public function day(int $roundId): int;
}
