<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/** What one blow did: whether it hit, the damage dealt, and the target's hit points afterwards (0 or more); `defeated` is true at 0. */
final readonly class CombatResult
{
    public function __construct(public bool $hit, public int $damage, public int $targetHp, public bool $defeated) {}
}
