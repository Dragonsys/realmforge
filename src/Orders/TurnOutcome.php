<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What happened when a turn was settled, as the ruleset's `settle()` hook receives it: who moved (unit id => [from, to]; a unit that
 * fell back after being pushed out counts as having moved), who was dislodged and who was destroyed (unit ids), and the places that
 * ended empty after a tie (standoffs). A turn in which every unit held has none of them.
 *
 * `orders` holds the turn's orders of the ruleset's own (extra) types, which the resolver does not know and leaves holding: one entry
 * for each, with the unit it was given to, that unit's side, the order's `type`, the `place` it names (what the player sent as `to` or
 * `at`, or null), `from` (or null) and the decoded `extra` values. Orders of the core types are not listed; the outcome above tells what
 * they came to. An order is listed even when its unit was destroyed in the same turn.
 *
 * The orders given to units come first, lowest unit id first, each with `slot` null. After them come the orders a side gave as a whole,
 * with no unit (an extra type with `scope: side`): `unit` is null, `from` is null, `slot` is the slot the order held among its side's
 * orders of this kind, and they run in order of side id and then slot.
 */
final readonly class TurnOutcome
{
    /**
     * @param array<int,array{0:string,1:string}> $moved
     * @param list<int> $dislodged
     * @param list<int> $destroyed
     * @param list<string> $standoffs
     * @param list<array{unit:?int, side:int, type:string, place:?string, from:?string, extra:array<string,mixed>, slot:?int}> $orders
     */
    public function __construct(
        public int $roundId,
        public int $turnNo,
        public array $moved = [],
        public array $dislodged = [],
        public array $destroyed = [],
        public array $standoffs = [],
        public array $orders = [],
    ) {}
}
