<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * One stored empire: its row in `empires` plus its game state. $turns are the model's turns: daily turns, or action
 * turns in ContinuousWithActions (WorldCalendar has none). EmpireStore loads and saves it; services change
 * $state and the bookkeeping fields, then save it inside the same transaction.
 */
final class Empire
{
    public function __construct(
        public readonly int $id,
        public readonly int $roundId,
        public readonly int $userId,
        public readonly string $name,
        public EmpireState $state,
        public int $turns = 0,
        public int $turnsUsed = 0,
        public int $score = 0,
        public int $marketTurn = -1,
        public int $marketBought = 0,
        public int $starterBought = 0,
        public int $createdAt = 0,
        public ?int $lastTurnAt = null,
        /** ContinuousWithActions: economy ticks are applied up to this time */
        public ?int $tickedAt = null,
        /** WorldCalendar: in-game days up to this one are applied */
        public ?int $worldDay = null,
        /** Rulesets with a nightly run: it has been applied up to this time */
        public ?int $nightlyAt = null,
        /** When the empire gave up its new-empire protection early (combat.leave_protection), or null */
        public ?int $protectionEndedAt = null,
        /** The ruleset's net worth for the empire, worked out with its score */
        public int $networth = 0,
        /** @var array<string,int|float> the ruleset's ranking columns, key => number, worked out with its score */
        public array $columns = [],
    ) {}
}
