<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Random;

/** Repeatable dice for the Traders tests: a Mersenne Twister with a seed, so the same seed gives the same universe. */
final class TradersDice implements Random
{
    private \Random\Randomizer $rng;

    public function __construct(int $seed)
    {
        $this->rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
    }

    public function between(float $min, float $max): float
    {
        return $this->rng->getFloat($min, $max, \Random\IntervalBoundary::ClosedClosed);
    }
}
