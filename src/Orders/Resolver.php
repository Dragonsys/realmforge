<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Settles a turn: every unit's order at once, from the same board (docs/ORDERS_PLAN.md#resolution). It is a pure function of the board
 * and the orders, with no database, no clock and no dice, so the same turn always settles the same way, whatever the order in which
 * the orders were given or the units were numbered.
 *
 * The steps are those of the plan. OrderNormaliser turns an order that cannot be carried out into a hold (step 1), SupportMap
 * finds the supports that count (step 2), MoveSolver works out the strengths and decides every move (steps 3 to 5), and Dislodgement
 * says what becomes of the units that were pushed out. Everything is visited by unit id or place key.
 */
final class Resolver
{
    private function __construct(
        private readonly Board $board,
        private readonly Normalised $normal,
        private readonly SupportMap $supports,
        private readonly MoveSolver $solver,
        private readonly Movement $movement,
        /** @var list<string> */
        private readonly array $standoffs,
        /** @var array<int,?string> */
        private readonly array $retreats,
    ) {}

    /**
     * @param list<Order> $orders at most one for a unit; a unit with none holds
     * @throws \InvalidArgumentException when two units stand on one place or a unit has more than one order
     */
    public static function resolve(Board $board, array $orders, ?ResolveRules $rules = null): Outcome
    {
        $rules ??= new ResolveRules();
        $at = $board->standing();
        $normal = (new OrderNormaliser($board, $rules))->normalise($orders);
        $supports = new SupportMap($board, $normal->orders, $at, $rules);
        $solver = new MoveSolver($board, $normal->orders, $at, $supports);
        $movement = Movement::of($board, $solver->dest, $solver->solve());
        $standoffs = $solver->standoffs($movement->occupied);
        $retreats = (new Dislodgement($board, $normal->orders, $rules))->resolve($movement->dislodgedBy, $movement->occupied, $standoffs);
        $resolver = new self($board, $normal, $supports, $solver, $movement, $standoffs, $retreats);
        return new Outcome($resolver->results(), $standoffs);
    }

    /** @return array<int,UnitResult> */
    private function results(): array
    {
        $out = [];
        foreach ($this->board->ids() as $id) {
            $out[$id] = $this->result($id);
        }
        return $out;
    }

    private function result(int $id): UnitResult
    {
        $unit = $this->board->units[$id];
        $order = $this->normal->orders[$id];
        $moved = $this->movement->after[$id] !== $unit['place'];
        $detail = $this->detail($id, $order, $moved);
        $end = $this->movement->after[$id];
        $outcome = $this->outcome($order, $moved, $detail);
        $by = $this->movement->dislodgedBy[$id] ?? null;
        if ($by !== null) {
            $end = $this->retreats[$id];
            $detail = ['dislodged_by' => $by, 'before' => $outcome] + $detail;
            $outcome = $end === null ? UnitResult::DESTROYED : UnitResult::RETREATED;
        }
        return new UnitResult($id, $unit['side'], $unit['place'], $end, $order->applied(), $outcome, $this->normal->reasons[$id] ?? null, $detail);
    }

    /**
     * How the unit's own order came out, whatever became of the unit afterwards.
     * @param array<string,mixed> $detail
     */
    private function outcome(Order $order, bool $moved, array $detail): string
    {
        if ($order->isMove()) {
            return $moved ? UnitResult::MOVED : UnitResult::BOUNCED;
        }
        return match ($detail['support'] ?? null) {
            'effective' => UnitResult::SUPPORTED,
            'cut' => UnitResult::CUT,
            'void' => UnitResult::VOID,
            default => UnitResult::HELD,
        };
    }

    /** @return array<string,mixed> */
    private function detail(int $id, Order $order, bool $moved): array
    {
        if ($order->isMove()) {
            $detail = ['full' => $this->solver->strength($id), 'push' => $this->solver->push($id)];
            if (!$moved && in_array($this->solver->dest[$id], $this->standoffs, true)) {
                $detail['standoff'] = true;
            }
        } else {
            $detail = ['strength' => $this->solver->strength($id)];
        }
        $support = $this->supports->state($id);
        if ($support !== null) {
            $detail['support'] = $support;
        }
        $cutter = $this->supports->cutBy($id);
        if ($cutter !== null) {
            $detail['cut_by'] = $cutter;
        }
        return $detail;
    }
}
