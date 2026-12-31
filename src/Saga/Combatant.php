<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * One fighter in a fight: a character, a companion, a monster or another player's saved stats. The stats are the effective ones (gear
 * and any temporary changes already counted), so a monster and a player's character are handled alike.
 */
final readonly class Combatant
{
    /**
     * @param array<string,int> $stats stat key => value; a stat that is missing counts as 0
     * @param array<string,array<string,mixed>> $buffs the fighter's timed effects (CharacterState::$buffs)
     */
    public function __construct(public array $stats, public int $hp, public array $buffs = []) {}

    public function stat(string $key): int
    {
        return $this->stats[$key] ?? 0;
    }
}
