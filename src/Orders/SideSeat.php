<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * A side about to join a round: the seat it takes (null for a side that is spawned), the name it gives itself, the player, and
 * what the seat starts with as the ruleset's config lists it (place key => unit type; empty for a spawned side).
 */
final readonly class SideSeat
{
    /** @param array<string,string> $start place key => unit type */
    public function __construct(
        public ?string $key,
        public string $name,
        public int $userId,
        public array $start = [],
    ) {}
}
