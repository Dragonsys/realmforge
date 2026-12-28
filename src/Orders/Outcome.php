<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What the resolver returns for a turn: a result for every unit on the board, by unit id, and the places that ended empty after a
 * tie (standoffs). It holds plain values only; the settlement turns it into rows, map changes and the ruleset's TurnOutcome.
 */
final readonly class Outcome
{
    /**
     * @param array<int,UnitResult> $units by unit id, lowest first
     * @param list<string> $standoffs place keys in order
     */
    public function __construct(public array $units, public array $standoffs = []) {}

    /**
     * Where each unit still in play stands now.
     * @return array<int,string> unit id => place key
     */
    public function positions(): array
    {
        $out = [];
        foreach ($this->units as $id => $result) {
            if ($result->end !== null) {
                $out[$id] = $result->end;
            }
        }
        return $out;
    }

    /**
     * What the ruleset's `settle()` hook is told. A unit that fell back to another place counts as having moved.
     * @param list<array{unit:?int, side:int, type:string, place:?string, from:?string, extra:array<string,mixed>, slot:?int}> $orders the turn's orders of extra types
     */
    public function toTurnOutcome(int $roundId, int $turnNo, array $orders = []): TurnOutcome
    {
        $moved = [];
        $dislodged = [];
        $destroyed = [];
        foreach ($this->units as $id => $result) {
            if ($result->end !== null && $result->end !== $result->start) {
                $moved[$id] = [$result->start, $result->end];
            }
            if ($result->dislodged()) {
                $dislodged[] = $id;
            }
            if ($result->outcome === UnitResult::DESTROYED) {
                $destroyed[] = $id;
            }
        }
        return new TurnOutcome($roundId, $turnNo, $moved, $dislodged, $destroyed, $this->standoffs, $orders);
    }

    /** The board once the turn is settled: the same places, the units that survived, standing where they ended. */
    public function after(Board $board): Board
    {
        $units = [];
        foreach ($board->units as $id => $unit) {
            $end = $this->units[$id]->end ?? null;
            if ($end !== null) {
                $units[$id] = ['side' => $unit['side'], 'type' => $unit['type'], 'power' => $unit['power'], 'place' => $end];
            }
        }
        return new Board($board->terrain, $board->adjacent, $units, $board->types);
    }
}
