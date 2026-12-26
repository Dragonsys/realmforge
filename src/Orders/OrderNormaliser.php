<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Step 1 of the resolver (docs/ORDERS_PLAN.md#resolution): every order is checked again against the real board, and one that cannot
 * be carried out becomes a hold with a reason. A unit with no order holds. Nothing here refuses a turn or touches another unit's order.
 *
 * What a support names is not checked here (whether anything matching is going on there is step 2); only that it could be written:
 * a place next to the supporter that its type may enter, and for a move, a starting place next to the place entered.
 *
 * @internal part of Resolver
 */
final class OrderNormaliser
{
    public function __construct(private readonly Board $board, private readonly ResolveRules $rules) {}

    /**
     * @param list<Order> $orders the orders given, at most one for a unit; orders for units that are not on the board are ignored
     * @throws \InvalidArgumentException when a unit has more than one order
     */
    public function normalise(array $orders): Normalised
    {
        $given = [];
        foreach ($orders as $order) {
            if (isset($given[$order->unit])) {
                throw new \InvalidArgumentException("Unit {$order->unit} has more than one order");
            }
            $given[$order->unit] = $order;
        }
        $result = [];
        $reasons = [];
        foreach ($this->board->ids() as $id) {
            $order = $given[$id] ?? Order::hold($id);
            $reason = $this->refusal($id, $order);
            if ($reason !== null) {
                $reasons[$id] = $reason;
                $order = Order::hold($id, $order->retreat);
            }
            $result[$id] = $order;
        }
        return new Normalised($result, $reasons);
    }

    /** Why the unit cannot carry out its order, or null when it can. */
    private function refusal(int $id, Order $order): ?string
    {
        return match ($order->type) {
            'hold' => null,
            'move' => $this->moveRefusal($id, $order),
            'support' => $this->supportRefusal($id, $order),
            default => 'unknown_order',
        };
    }

    private function moveRefusal(int $id, Order $order): ?string
    {
        if (!$this->board->moves($this->board->units[$id]['type'])) {
            return 'cannot_move';
        }
        return $order->to === null ? 'bad_order' : $this->reach($id, $order->to);
    }

    private function supportRefusal(int $id, Order $order): ?string
    {
        if (!$this->rules->support) {
            return 'support_off';
        }
        if ($order->at !== null && $order->to === null && $order->from === null) {
            return $this->reach($id, $order->at);
        }
        if ($order->at === null && $order->to !== null && $order->from !== null) {
            return $this->moveSupportRefusal($id, $order->from, $order->to);
        }
        return 'bad_order';
    }

    /** A support of the move from $from into $to: the supporter must be able to reach $to, and the mover must stand next to it. */
    private function moveSupportRefusal(int $id, string $from, string $to): ?string
    {
        $reason = $this->reach($id, $to);
        if ($reason !== null) {
            return $reason;
        }
        if (!isset($this->board->terrain[$from]) || $from === $this->board->units[$id]['place']) {
            return 'bad_place';
        }
        if ($from === $to) {
            return 'bad_order';
        }
        return in_array($from, $this->board->adjacent[$to] ?? [], true) ? null : 'not_adjacent';
    }

    /** Why the unit may not go to or support at $place: it is no place of the map or the unit's own, not next to it, or forbidden ground. */
    private function reach(int $id, string $place): ?string
    {
        $unit = $this->board->units[$id];
        if (!isset($this->board->terrain[$place]) || $place === $unit['place']) {
            return 'bad_place';
        }
        if (!in_array($place, $this->board->adjacent[$unit['place']] ?? [], true)) {
            return 'not_adjacent';
        }
        return $this->board->enters($unit['type'], $place) ? null : 'blocked_terrain';
    }
}
