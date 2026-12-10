<?php

declare(strict_types=1);

namespace Realmforge\Engine;

/**
 * One stored empire: its row in `empires` plus its game state. EmpireStore loads and saves it; services change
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
    ) {}
}
