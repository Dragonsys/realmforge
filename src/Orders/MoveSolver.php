<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Steps 3 to 5 of the resolver (docs/ORDERS_PLAN.md#resolution): the strengths of every order, and which moves succeed.
 *
 * Each move has a `full` strength (the mover's power and its effective supports), a `push` against whatever stands in the place it
 * enters (zero against a unit of its own side, and without the supports of the occupant's side against any other) and a `block`
 * against rivals aiming at the same place (the full strength, or zero for the loser of a head-to-head). A move succeeds when its push is
 * strictly greater than the block of every rival and than what the occupant holds with, so a tie always favours nobody.
 *
 * Whether a move succeeds can depend on whether its occupant gets away. The moves are decided in repeated passes over the unit ids,
 * and a move is decided only when it is certain, whatever happens to the units it waits for: it fails if it would fail even when the
 * occupant leaves, and succeeds if it would succeed even when the occupant stays. When a pass decides nothing, what is left are rings of
 * moves, each into the place the next one leaves, and a ring turns together.
 *
 * @internal part of Resolver
 */
final class MoveSolver
{
    /** @var array<int,string> mover => the place it enters, lowest unit id first */
    public readonly array $dest;

    /** @var array<string,list<int>> place => the movers aiming at it */
    private array $into = [];

    /** @var array<int,int> mover => full strength */
    private array $full = [];

    /** @var array<int,int> mover => block strength */
    private array $block = [];

    /** @var array<int,bool> mover => whether its move succeeds, as far as it is decided */
    private array $decided = [];

    /**
     * @param array<int,Order> $orders every unit's normalised order, lowest unit id first
     * @param array<string,int> $at place key => the unit standing on it
     */
    public function __construct(
        private readonly Board $board,
        private readonly array $orders,
        private readonly array $at,
        private readonly SupportMap $supports,
    ) {
        $dest = [];
        foreach ($orders as $id => $order) {
            if ($order->isMove()) {
                $dest[$id] = $order->to ?? throw new \LogicException("The move of unit $id names no place");
                $this->into[$dest[$id]][] = $id;
            }
        }
        $this->dest = $dest;
        foreach (array_keys($dest) as $mover) {
            $this->full[$mover] = $this->board->units[$mover]['power'] + count($this->supports->moveSupporters($mover));
        }
        foreach (array_keys($dest) as $mover) {
            $this->block[$mover] = $this->losesHeadToHead($mover) ? 0 : $this->full[$mover];
        }
    }

    /**
     * Decide every move.
     * @return array<int,bool> mover => whether its move succeeds
     */
    public function solve(): array
    {
        while (count($this->decided) < count($this->dest)) {
            if (!$this->pass()) {
                $this->turnRings();
            }
        }
        return $this->decided;
    }

    /** The strength of a unit's order: a mover's full strength, what a unit that stays holds with otherwise. */
    public function strength(int $unit): int
    {
        return $this->full[$unit] ?? $this->hold($unit);
    }

    /** What a decided move pushes with against the place it enters. */
    public function push(int $mover): int
    {
        $occupant = $this->at[$this->dest[$mover]] ?? null;
        return $this->pushWith($mover, $occupant, $occupant === null || ($this->decided[$occupant] ?? false));
    }

    /**
     * The places that ended empty although two or more moves aimed at them with the same highest strength.
     * @param array<string,true> $occupied the places a unit that was not dislodged ends on
     * @return list<string> in order
     */
    public function standoffs(array $occupied): array
    {
        $out = [];
        foreach ($this->into as $place => $movers) {
            if (count($movers) < 2 || isset($occupied[$place])) {
                continue;
            }
            $blocks = array_map(fn(int $m): int => $this->block[$m], $movers);
            rsort($blocks);
            if ($blocks[0] === $blocks[1]) {
                $out[] = $place;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    // ------------------------------------------------------------------ strengths

    /** What a unit that stays holds its place with: its power and the effective supports of its hold (a mover has none). */
    private function hold(int $unit): int
    {
        return $this->board->units[$unit]['power'] + count($this->supports->holdSupporters($unit));
    }

    /**
     * How hard a move hits what stands in the place it enters. Against an empty place, or one whose unit leaves, that is its full
     * strength. Against a unit that stays, or one coming the other way, it is nothing when that unit is on the mover's own side, and
     * otherwise the mover's power with the supports that do not come from the occupant's side.
     */
    private function pushWith(int $mover, ?int $occupant, bool $leaves): int
    {
        if ($occupant === null || $leaves) {
            return $this->full[$mover];
        }
        $side = $this->board->units[$occupant]['side'];
        if ($side === $this->board->units[$mover]['side']) {
            return 0;
        }
        $help = array_filter($this->supports->moveSupporters($mover), fn(int $s): bool => $this->board->units[$s]['side'] !== $side);
        return $this->board->units[$mover]['power'] + count($help);
    }

    /** The move that comes the other way, from the place this one enters into this one's own place: a head-to-head. */
    private function opposing(int $mover): ?int
    {
        $occupant = $this->at[$this->dest[$mover]] ?? null;
        $them = $occupant === null ? null : ($this->dest[$occupant] ?? null);
        return $them !== null && $them === $this->board->units[$mover]['place'] ? $occupant : null;
    }

    private function losesHeadToHead(int $mover): bool
    {
        $other = $this->opposing($mover);
        return $other !== null && $this->pushWith($other, $mover, false) > $this->full[$mover];
    }

    // ------------------------------------------------------------------ deciding

    /**
     * Whether a move succeeds, given whether the unit in the place it enters leaves.
     */
    private function succeeds(int $mover, bool $leaves): bool
    {
        $place = $this->dest[$mover];
        $occupant = $this->at[$place] ?? null;
        $push = $this->pushWith($mover, $occupant, $leaves);
        foreach ($this->into[$place] as $rival) {
            if ($rival !== $mover && $push <= $this->block[$rival]) {
                return false;
            }
        }
        if ($occupant === null || $leaves) {
            return true;
        }
        $holds = $this->opposing($mover) !== null ? $this->full[$occupant] : $this->hold($occupant);
        return $push > $holds;
    }

    /**
     * How a move stands with what is decided so far: whether it would succeed in the best case, and in the worst. They are the
     * same unless it enters the place of a unit that moves elsewhere and has not been decided yet.
     * @return array{0:bool, 1:bool}
     */
    private function outlook(int $mover): array
    {
        $occupant = $this->at[$this->dest[$mover]] ?? null;
        if ($occupant === null) {
            $sure = $this->succeeds($mover, true);
        } elseif (!$this->orders[$occupant]->isMove() || $this->opposing($mover) !== null) {
            $sure = $this->succeeds($mover, false);
        } elseif (isset($this->decided[$occupant])) {
            $sure = $this->succeeds($mover, $this->decided[$occupant]);
        } else {
            return [$this->succeeds($mover, true), $this->succeeds($mover, false)];
        }
        return [$sure, $sure];
    }

    /** One pass over the undecided moves by unit id. @return bool whether it decided any */
    private function pass(): bool
    {
        $progress = false;
        foreach (array_keys($this->dest) as $mover) {
            if (isset($this->decided[$mover])) {
                continue;
            }
            [$best, $worst] = $this->outlook($mover);
            if (!$best || $worst) {
                $this->decided[$mover] = $worst;
                $progress = true;
            }
        }
        return $progress;
    }

    /** Every move still undecided waits on another, so they form rings: each one succeeds, a rotation. */
    private function turnRings(): void
    {
        $seen = [];
        $rings = [];
        foreach (array_keys($this->dest) as $start) {
            $path = [];
            $mover = isset($this->decided[$start]) ? null : $start;
            while ($mover !== null && !isset($seen[$mover])) {
                $seen[$mover] = true;
                $path[] = $mover;
                $mover = $this->waitsOn($mover);
            }
            if ($mover !== null && in_array($mover, $path, true)) {
                $rings = [...$rings, ...array_slice($path, (int)array_search($mover, $path, true))];
            }
        }
        if ($rings === []) {
            throw new \LogicException('Moves are waiting on each other, but not in a ring');
        }
        foreach ($rings as $mover) {
            $this->decided[$mover] = true;
        }
    }

    /** The undecided move of the unit standing in the place this move enters, or null. */
    private function waitsOn(int $mover): ?int
    {
        $occupant = $this->at[$this->dest[$mover]] ?? null;
        return $occupant !== null && isset($this->dest[$occupant]) && !isset($this->decided[$occupant]) ? $occupant : null;
    }
}
