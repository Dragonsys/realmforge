<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What a ruleset's `settle()` hook adds to a turn and changes in it. Everything but `news` is optional.
 *
 * - `news`: items for the news (language keys with parameters, never finished English).
 * - `notes`: lines for each side's report, by side id.
 * - `states`: a side's new `state` (side id => the whole array, which replaces what was stored; a side left out keeps its own).
 * - `create`: units to add, each for a side, of a unit type, on a place; `name` is optional.
 * - `remove`: ids of units to take off the board, as a destroyed unit is.
 *
 * The settlement applies the changes in the same transaction, right after the hook returns and before the scores are worked out and
 * `roundEnd()` is asked: the units that are removed first, then the new ones, so a unit may be raised on the place of one that is
 * removed. A request the settlement cannot carry out (an unknown side or type, a place that is not on the map, one the type may not
 * enter or that is taken, a unit that is not in play, a state that cannot be stored) throws InvalidSettleResult and the whole turn is
 * rolled back.
 */
final readonly class SettleResult
{
    /**
     * @param list<array{event:string, params:array<string,mixed>, public:bool, side:?int}> $news
     * @param array<int,list<array{key:string, params:array<string,mixed>}>> $notes
     * @param array<int,array<string,mixed>> $states
     * @param list<array{side:int, type:string, place:string, name?:?string}> $create
     * @param list<int> $remove
     */
    public function __construct(
        public array $news = [],
        public array $notes = [],
        public array $states = [],
        public array $create = [],
        public array $remove = [],
    ) {}

    public static function none(): self
    {
        return new self();
    }
}
