<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What each side could see of the board at the start and at the end of a turn, as the map's own fog rules say (GameMap::sight(), the
 * places in sight of any of the side's units joined). A side's entry is the set of place keys, or null when nothing is hidden from it
 * (a game with no fog). A side with no entry sees nothing.
 *
 * A report shows an event to a side that saw any place it touched at the start or the end of the turn (docs/ORDERS_PLAN.md#the-turn-report).
 */
final readonly class Vision
{
    /**
     * @param array<int,?array<string,true>> $start side id => the places in sight when the turn began, or null for all
     * @param array<int,?array<string,true>> $end the same once the moves were made
     */
    public function __construct(public array $start = [], public array $end = []) {}

    /** Whether the side saw the place at the start of the turn or at its end. */
    public function saw(int $side, string $place): bool
    {
        return self::in($this->start, $side, $place) || self::in($this->end, $side, $place);
    }

    /** Whether the side sees the place once the turn is settled. */
    public function sawAtEnd(int $side, string $place): bool
    {
        return self::in($this->end, $side, $place);
    }

    /** @param array<int,?array<string,true>> $sets */
    private static function in(array $sets, int $side, string $place): bool
    {
        if (!array_key_exists($side, $sets)) {
            return false;
        }
        $seen = $sets[$side];
        return $seen === null || isset($seen[$place]);
    }
}
