<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * The board a turn is settled on: a plain snapshot with no database behind it. The places with their terrain, who is next to
 * whom, and every unit still in play with its side, type, power and place. The resolver reads it, and the ruleset's `settle()`
 * hook gets the board as it stands once the moves are made.
 *
 * `types` says what each unit type may do (whether it moves at all, and which terrain it may enter); a type that is not listed
 * may move and may enter anything, so a board built for a test needs only the types it wants to restrict.
 */
final readonly class Board
{
    /**
     * @param array<string,string> $terrain place key => terrain key
     * @param array<string,list<string>> $adjacent place key => the places next to it
     * @param array<int,array{side:int, type:string, power:int, place:string}> $units by unit id
     * @param array<string,array{moves:bool, terrain:list<string>}> $types unit type => what it may do
     */
    public function __construct(
        public array $terrain = [],
        public array $adjacent = [],
        public array $units = [],
        public array $types = [],
    ) {}

    /** The ids of the units on the board, lowest first (the order in which everything is visited). @return list<int> */
    public function ids(): array
    {
        $ids = array_keys($this->units);
        sort($ids);
        return $ids;
    }

    /**
     * Who stands where.
     * @return array<string,int> place key => the unit standing on it
     * @throws \InvalidArgumentException when two units stand on one place
     */
    public function standing(): array
    {
        $at = [];
        foreach ($this->ids() as $id) {
            $place = $this->units[$id]['place'];
            if (isset($at[$place])) {
                throw new \InvalidArgumentException("Units {$at[$place]} and $id stand on the same place ($place)");
            }
            $at[$place] = $id;
        }
        return $at;
    }

    /** Whether units of the type move at all. */
    public function moves(string $type): bool
    {
        return $this->types[$type]['moves'] ?? true;
    }

    /** Whether units of the type may stand on a place, by its terrain. */
    public function enters(string $type, string $place): bool
    {
        $allowed = $this->types[$type]['terrain'] ?? null;
        return $allowed === null || in_array($this->terrain[$place] ?? '', $allowed, true);
    }
}
