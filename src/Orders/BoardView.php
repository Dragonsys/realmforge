<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What the writer of an order may know, for OrdersRulesetInterface::checkOrder(): the terrain of every place they can see, who
 * is next to whom there, and their own units (id => type, place). It holds nothing about anyone else's units, so a check made on
 * it cannot reveal what stands on a place the writer cannot see.
 *
 * It also says who the writer is: their side's id, the seat it took (null for a spawned side) and the values the ruleset keeps for
 * it (`ord_sides.state`), all of which are the writer's own to know.
 */
final readonly class BoardView
{
    /**
     * @param array<string,string> $terrain place key => terrain key
     * @param array<string,list<string>> $adjacent place key => the places next to it
     * @param array<int,array{type:string, place:string}> $own the writer's units by id
     * @param array<string,mixed> $state the writer's side's own values
     */
    public function __construct(
        public array $terrain = [],
        public array $adjacent = [],
        public array $own = [],
        public int $side = 0,
        public ?string $seat = null,
        public array $state = [],
    ) {}
}
