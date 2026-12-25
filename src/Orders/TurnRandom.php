<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Random;

/**
 * The dice a turn's settlement hands the ruleset (docs/ORDERS_PLAN.md#the-family-contract): seeded from the round and the turn number,
 * so settling the same turn again gives the same numbers. The resolver itself uses none.
 */
final class TurnRandom implements Random
{
    private int $count = 0;

    public function __construct(private int $roundId, private int $turnNo) {}

    public function between(float $min, float $max): float
    {
        $raw = hexdec(substr(hash('sha256', 'orders:' . $this->roundId . ':' . $this->turnNo . ':' . $this->count++), 0, 12));
        return $max <= $min ? $min : $min + ($max - $min) * $raw / 0xFFFFFFFFFFFF;
    }
}
