<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * One move in a fight: who acts (`actor`, an index into the party or the foes as `side` says) and, for a blow, who it is aimed at
 * (`target`, an index into the other side). `kind` is `attack`; a ruleset class adds kinds of its own (a skill, a flight).
 */
final readonly class CombatAction
{
    public const ATTACK = 'attack';
    public const PARTY = 'party';
    public const FOES = 'foes';

    public function __construct(
        public string $kind = self::ATTACK,
        public string $side = self::PARTY,
        public int $actor = 0,
        public int $target = 0,
    ) {}
}
