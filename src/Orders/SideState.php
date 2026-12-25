<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/** A side as the ruleset's score and round-end hooks read it: who it is, whether it is still in play, how many units it has, and its own values. */
final readonly class SideState
{
    /** @param array<string,mixed> $state the ruleset's own values (ord_sides.state) */
    public function __construct(
        public int $sideId,
        public string $name,
        public string $status,
        public int $units,
        public array $state = [],
    ) {}
}
