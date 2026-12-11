<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** The live dice: the system's cryptographically secure generator. */
final class SystemRandom implements Random
{
    private const STEPS = 1_000_000;

    public function between(float $min, float $max): float
    {
        if ($max <= $min) {
            return $min;
        }
        return $min + ($max - $min) * random_int(0, self::STEPS) / self::STEPS;
    }
}
