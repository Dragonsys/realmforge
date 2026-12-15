<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * One stored empire: its row in `empires` plus its game state. $turns are the model's turns: daily turns, or action
 * turns in ContinuousWithActions (WorldCalendar has none). EmpireStore loads and saves it; services change
 * $state and the bookkeeping fields, then save it inside the same transaction.
 *
 * An empire is `active` (in play), or out of play: `dead`, or `out` (a state the ruleset words, such as banished).
 */
final class Empire
{
    public const ACTIVE = 'active';
    public const DEAD = 'dead';
    public const OUT = 'out';

    /** The states that leave play. */
    public const FALLEN = [self::DEAD, self::OUT];

    /**
     * Set by a service inside the empire's change to bring it down for a reason the numbers do not show (a kill): the
     * state it falls to (`dead` or `out`), the reason key and the empire that did it (null for none). The engine acts
     * on it when the change ends (Defeat::check()).
     * @var ?array{state:string, reason:string, by:?int}
     */
    public ?array $fall = null;

    /** The empire whose action this change is, set by the attack, op or action services; named in the fallen empire's notice. */
    public ?int $hitBy = null;

    /**
     * Set by a service inside the empire's change when what it did ends the round: the declared winner (an empire id, or
     * null for none) and the reason key. RoundEnd closes the round when the change ends.
     * @var ?array{winner:?int, reason:string}
     */
    public ?array $endRound = null;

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
        /** `active`, `dead` or `out` */
        public string $status = self::ACTIVE,
        /** When the empire left play, and why (a key of the ruleset's lang `reason.<key>`) */
        public ?int $outAt = null,
        public ?string $outReason = null,
        /** How many times the empire started again in this round */
        public int $restarts = 0,
    ) {}

    /** Is the empire in play (not dead and not out)? */
    public function inPlay(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
