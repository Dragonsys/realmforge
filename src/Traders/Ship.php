<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * A captain's ship as the database holds it (table tr_ships), as plain values. `turns` is what it held at the moment `turnsAt`: the turns
 * owed since then are paid the next time the ship is seen (Turns::accrue()). `multiplier` is what a jump costs in hundredths of a turn
 * (100 is a turn a jump) and `frac` the hundredths of a turn the ship owes already. `actedAt` is when its captain last did something with it.
 */
final readonly class Ship
{
    public function __construct(
        public int $id,
        public int $roundId,
        public int $userId,
        public string $name,
        public int $sector,
        public int $turns,
        public int $turnsAt,
        public int $multiplier,
        public int $frac,
        public int $turnsUsed,
        public int $score,
        public bool $warned,
        public int $createdAt,
        public int $actedAt,
    ) {}

    /** The ship with some of its values changed. @param array<string,mixed> $changes property => new value */
    public function with(array $changes): self
    {
        return new self(...array_replace(get_object_vars($this), $changes));
    }
}
