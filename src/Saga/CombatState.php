<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * A fight as it stands: the party (the character first, then any companions) against one foe or several. Both sides are lists so that a
 * group of foes and companions need no change to the contract; `round` counts from 1.
 */
final readonly class CombatState
{
    /**
     * @param list<Combatant> $party
     * @param list<Combatant> $foes
     */
    public function __construct(public array $party, public array $foes, public int $round = 1) {}
}
