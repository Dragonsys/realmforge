<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * Who holds each place of an Orders round, for the map: what the ruleset's optional `placeOwners()` hook says, checked before anyone
 * uses it. A place the map does not have, a side that is not in the round or is out of play, and a value that is not a side's id are
 * dropped; a hook that throws is logged and counts as no answer. A ruleset that leaves the hook alone is never asked.
 */
final class PlaceOwners
{
    public function __construct(
        private readonly OrdersRulesetInterface $ruleset,
        private readonly Settlement $settlement,
        private readonly SideStore $sides,
    ) {}

    /**
     * @return array<string,array{kind:string, ref:int, name:string}> place key => the side that holds it (kind `side`, its id and name)
     */
    public function of(int $roundId): array
    {
        try {
            $board = $this->settlement->board($roundId);
            $sides = $this->sides->states($roundId);
            /** @var array<mixed,mixed> $answer a ruleset's class is its own code, so the answer is checked, not trusted */
            $answer = $this->ruleset->placeOwners($board, $sides);
        } catch (\Throwable $e) {
            error_log("RealmForge: the place owners hook of '{$this->ruleset->key()}' failed: " . $e->getMessage());
            return [];
        }
        $playing = [];
        foreach ($sides as $side) {
            if ($side->status !== 'out') {
                $playing[$side->sideId] = $side->name;
            }
        }
        $out = [];
        foreach ($answer as $place => $side) {
            $place = (string)$place;
            if (isset($board->terrain[$place]) && is_int($side) && isset($playing[$side])) {
                $out[$place] = ['kind' => 'side', 'ref' => $side, 'name' => $playing[$side]];
            }
        }
        return $out;
    }
}
