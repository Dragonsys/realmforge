<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Step 2 of the resolver (docs/ORDERS_PLAN.md#resolution): which supports count. A support is matching when what it names is going
 * on (a hold at a place whose unit gave no move, or the very move from the first place into the second), and a matching support is
 * cut when a unit of another side has a valid move into the supporter's place, whether or not that move succeeds. A support of a move
 * is not cut by a move that comes from the place being entered. A side never cuts its own support, and `orders.support.foreign`
 * off makes a support for another side's unit void.
 *
 * A support that does not match is void, and changes nothing. Only effective supports (matching and not cut) are kept in the lists
 * the strengths are worked out from.
 *
 * @internal part of Resolver
 */
final class SupportMap
{
    /** @var array<int,string> support unit => `effective`, `cut` or `void` */
    private array $state = [];

    /** @var array<int,int> cut support unit => the unit whose move cut it (the lowest id when several did) */
    private array $cutBy = [];

    /** @var array<int,list<int>> unit holding => the effective supports of its hold */
    private array $holds = [];

    /** @var array<int,list<int>> moving unit => the effective supports of its move */
    private array $moves = [];

    /**
     * @param array<int,Order> $orders every unit's normalised order, lowest unit id first
     * @param array<string,int> $at place key => the unit standing on it
     */
    public function __construct(
        private readonly Board $board,
        private readonly array $orders,
        private readonly array $at,
        private readonly ResolveRules $rules,
    ) {
        foreach ($orders as $id => $order) {
            if ($order->type === 'support') {
                $this->classify($id, $order);
            }
        }
    }

    /** `effective`, `cut` or `void` for a support unit, null for any other unit. */
    public function state(int $unit): ?string
    {
        return $this->state[$unit] ?? null;
    }

    public function cutBy(int $unit): ?int
    {
        return $this->cutBy[$unit] ?? null;
    }

    /** @return list<int> the units whose effective support backs the hold of $unit */
    public function holdSupporters(int $unit): array
    {
        return $this->holds[$unit] ?? [];
    }

    /** @return list<int> the units whose effective support backs the move of $unit */
    public function moveSupporters(int $unit): array
    {
        return $this->moves[$unit] ?? [];
    }

    private function classify(int $id, Order $order): void
    {
        $target = $this->backed($id, $order);
        if ($target === null) {
            $this->state[$id] = 'void';
            return;
        }
        $cutter = $this->cutter($id, $order);
        if ($cutter !== null) {
            $this->state[$id] = 'cut';
            $this->cutBy[$id] = $cutter;
            return;
        }
        $this->state[$id] = 'effective';
        if ($order->at !== null) {
            $this->holds[$target][] = $id;
        } else {
            $this->moves[$target][] = $id;
        }
    }

    /** The unit a support really backs, or null when nothing matching is going on there (or the rules do not let it help that unit). */
    private function backed(int $id, Order $order): ?int
    {
        $place = $order->at ?? $order->from;
        $target = $place === null ? null : ($this->at[$place] ?? null);
        if ($target === null) {
            return null;
        }
        $goal = $this->orders[$target];
        $matches = $order->at !== null ? !$goal->isMove() : ($goal->isMove() && $goal->to === $order->to);
        $allowed = $this->rules->foreign || $this->board->units[$id]['side'] === $this->board->units[$target]['side'];
        return $matches && $allowed ? $target : null;
    }

    /** The unit of another side with a valid move into the supporter's place that cuts its support, or null. */
    private function cutter(int $id, Order $order): ?int
    {
        $own = $this->board->units[$id];
        foreach ($this->orders as $mover => $attack) {
            if (!$attack->isMove() || $attack->to !== $own['place'] || $this->board->units[$mover]['side'] === $own['side']) {
                continue;
            }
            // the unit under attack cannot cancel a support against itself by striking back at the supporter
            if ($order->at === null && $this->board->units[$mover]['place'] === $order->to) {
                continue;
            }
            return $mover;
        }
        return null;
    }
}
