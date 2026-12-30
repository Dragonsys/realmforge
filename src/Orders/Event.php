<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * One thing that happened in a settled turn, cut from the resolver's outcome (docs/ORDERS_PLAN.md#the-turn-report): the row of
 * `ord_events`, and what each side's report is cut from.
 *
 * `placeA` and `placeB` are the places it touches, and what they mean depends on the kind. A `move` goes from `placeA` to `placeB`. A
 * `bounce` is a move from `placeA` that was stopped at `placeB`. A `standoff` is the one place `placeA` that several moves met at and
 * that stayed empty. A `cut` is the support given at `placeA`, cut by a move that came from `placeB`. A `void` is a support at
 * `placeA` that backed nothing. A `dislodge` is the unit that stood on `placeA`, pushed out by a move that came from `placeB`; a
 * `retreat` is that unit falling back to `placeB`, and a `destroy` is it having nowhere to go. A `create` is a unit the
 * ruleset's `settle()` hook added at `placeA`, and a `remove` one it took off the board from `placeA`; Applied cuts those, after the movement's own events.
 *
 * `units` are the units involved, the main one first (the mover, the supporter, the one pushed out); for a bounce and a cut the second
 * is the unit that stopped the move or made the cut, for a dislodgement and a destruction the one that pushed it out, and for a
 * standoff they are all the units that met.
 */
final readonly class Event
{
    public const MOVE = 'move';
    public const BOUNCE = 'bounce';
    public const STANDOFF = 'standoff';
    public const CUT = 'cut';
    public const VOID = 'void';
    public const DISLODGE = 'dislodge';
    public const RETREAT = 'retreat';
    public const DESTROY = 'destroy';
    public const CREATE = 'create';
    public const REMOVE = 'remove';

    /** The kinds the resolver's outcome is cut into, in the order a report tells them (`create` and `remove` come after them, from the settle hook). */
    public const KINDS = [self::MOVE, self::BOUNCE, self::STANDOFF, self::CUT, self::VOID, self::DISLODGE, self::RETREAT, self::DESTROY];

    /**
     * @param list<int> $units
     * @param list<int> $actors the sides involved, lowest id first
     * @param array<string,mixed> $detail
     */
    public function __construct(
        public string $kind,
        public ?string $placeA,
        public ?string $placeB,
        public array $units,
        public array $actors,
        public array $detail = [],
    ) {}
}
