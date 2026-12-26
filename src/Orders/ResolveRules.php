<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * The few rules of a ruleset that change how the resolver settles a turn: whether support orders exist (`orders.support.enabled`)
 * and may help another side's unit (`orders.support.foreign`), and what happens to a unit that is pushed out: `destroy` it, or let
 * it `retreat` to one of up to `retreatChoices` places it listed (`resolution.dislodged` and `resolution.retreat.max_choices`).
 */
final readonly class ResolveRules
{
    public function __construct(
        public bool $support = true,
        public bool $foreign = true,
        public string $dislodged = 'destroy',
        public int $retreatChoices = 0,
    ) {}
}
