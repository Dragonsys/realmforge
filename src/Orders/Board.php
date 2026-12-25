<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * The board a turn is settled on: a plain snapshot with no database behind it. The places with their terrain, who is next to
 * whom, and every unit still in play with its side, type, power and place. The resolver of phase 3 reads it and the ruleset's
 * `settle()` hook gets it.
 */
final readonly class Board
{
    /**
     * @param array<string,string> $terrain place key => terrain key
     * @param array<string,list<string>> $adjacent place key => the places next to it
     * @param array<int,array{side:int, type:string, power:int, place:string}> $units by unit id
     */
    public function __construct(
        public array $terrain = [],
        public array $adjacent = [],
        public array $units = [],
    ) {}
}
