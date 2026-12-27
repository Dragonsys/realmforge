<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * A side as the ruleset's hooks read it: who it is, the seat it took (null for a spawned side), whether it is still in play, how many
 * units it has, and its own values. `settle()` gets every side of the round this way, whatever its status, as do `score()` and
 * `roundEnd()`.
 */
final readonly class SideState
{
    /**
     * @param array<string,mixed> $state the ruleset's own values (ord_sides.state)
     * @param ?string $seat the seat's key, or null for a side that was spawned
     */
    public function __construct(
        public int $sideId,
        public string $name,
        public string $status,
        public int $units,
        public array $state = [],
        public ?string $seat = null,
    ) {}
}
