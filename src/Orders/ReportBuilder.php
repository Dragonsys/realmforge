<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Builds the report of a settled turn for each side (docs/ORDERS_PLAN.md#the-turn-report). It holds the facts of one turn and answers,
 * for a side, the body that is stored as JSON and later shown by the pages and the API. It touches no database.
 *
 * What goes into a side's report:
 * - `orders`: every one of the side's own units with the order it was given (null for none), the order as it was applied and why it
 *   was changed, and how it came out, always whatever the fog;
 * - `seen`: the other events of the turn that touched a place the side could see at the start or at the end of the turn, each with the
 *   parties it can name (null for one it could not see) and, as `reports.reveal` allows, the order behind it. An event whose units are all
 *   the side's own is left out, since `orders` tells it;
 * - `side_orders`: the orders the side gave as a whole, with no unit to carry them, each with its slot, type, place (or null) and values; only its
 *   own, whatever the fog, and never another side's;
 * - `changes`: the units the settle hook added to the side or took away from it, with the place, always whatever the fog (what other sides
 *   can see of them is in their `seen`);
 * - `board`: where the side's units and the units it sees stand now, and what the settle hook noted for it, its score and rank, and
 *   when the next turn closes.
 *
 * Places are kept as keys, for the reader to name.
 */
final class ReportBuilder
{
    /** @var array<int,array{unit:int, side:int, type:string, place:string}> the units the settle hook added, by id (they are not in the resolver's outcome) */
    private array $made = [];

    /** @var array<int,true> the units the settle hook took off the board */
    private array $gone = [];

    /**
     * @param list<Event> $events
     * @param array<int,array{name:string, score:int, rank:?int}> $sides every side of the round
     * @param array<int,array<int,array<string,mixed>>> $given side => unit => the order as written, for the units that had one
     * @param array<int,string> $names unit => the name its side gave it
     * @param array<int,list<array{key:string, params:array<string,mixed>}>> $notes side => what the settle hook noted
     * @param array<int,list<array{slot:int, type:string, place:?string, extra:array<string,mixed>}>> $sideOrders side => the orders it gave as a whole
     * @param string $reveal `all`, `seen` or `none` (`reports.reveal`)
     * @param Applied $applied the units the settle hook added and took away: the board leaves the removed ones out and shows the new ones,
     *     and their events are in $events
     */
    public function __construct(
        private readonly int $turnNo,
        private readonly int $resolvedAt,
        private readonly Board $before,
        private readonly Outcome $outcome,
        private readonly array $events,
        private readonly Vision $vision,
        private readonly array $sides,
        private readonly array $given,
        private readonly array $names,
        private readonly array $notes,
        private readonly ?int $nextDeadline,
        private readonly string $reveal,
        private readonly Applied $applied = new Applied(),
        private readonly array $sideOrders = [],
    ) {
        foreach ($applied->created as $unit) {
            $this->made[$unit['unit']] = $unit;
        }
        $this->gone = array_fill_keys(array_column($applied->removed, 'unit'), true);
    }

    /**
     * The side's report.
     * @return array<string,mixed>
     */
    public function forSide(int $side): array
    {
        [$seen, $summary] = $this->seen($side);
        return [
            'turn' => $this->turnNo,
            'resolved_at' => $this->resolvedAt,
            'summary' => $summary,
            'orders' => $this->orders($side),
            'side_orders' => $this->sideOrders[$side] ?? [],
            'seen' => $seen,
            'board' => $this->board($side),
            'changes' => $this->changes($side),
            'notes' => $this->notes[$side] ?? [],
            'score' => $this->sides[$side]['score'] ?? 0,
            'rank' => $this->sides[$side]['rank'] ?? null,
            'next_deadline' => $this->nextDeadline,
        ];
    }

    // ------------------------------------------------------------------ the side's own units

    /** @return list<array<string,mixed>> */
    private function orders(int $side): array
    {
        $byUnit = [];
        foreach ($this->events as $e) {
            if ($e->units !== []) {
                $byUnit[$e->units[0]][$e->kind] = $e;
            }
        }
        $out = [];
        foreach ($this->outcome->units as $id => $r) {
            if ($r->side !== $side) {
                continue;
            }
            $entry = ['unit' => $id, 'type' => $this->before->units[$id]['type'], 'name' => $this->names[$id] ?? null,
                'from' => $r->start, 'to' => $r->end, 'given' => $this->given[$side][$id] ?? null, 'applied' => $r->applied,
                'reason' => $r->reason, 'outcome' => $r->outcome];
            $came = $r->dislodged() ? (string)($r->detail['before'] ?? '') : $r->outcome;
            if ($came === UnitResult::BOUNCED) {
                $entry['bounce'] = $this->bounce($side, $r, $byUnit[$id][Event::BOUNCE] ?? null);
            }
            $support = $r->detail['support'] ?? null;
            if (is_string($support)) {
                $entry['support'] = $support;
            }
            $cutter = $r->detail['cut_by'] ?? null;
            if (is_int($cutter) && isset($this->outcome->units[$cutter])) {
                $entry['cut'] = ['by' => $this->party($side, $cutter), 'from' => $this->placeSeen($side, $this->outcome->units[$cutter]->start)];
            }
            $attacker = $r->detail['dislodged_by'] ?? null;
            if (is_int($attacker) && isset($this->outcome->units[$attacker])) {
                $entry['dislodged'] = ['by' => $this->party($side, $attacker), 'from' => $this->placeSeen($side, $this->outcome->units[$attacker]->start),
                    'before' => $came];
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * What stopped one of the side's own moves: a `standoff`, a unit of its `own`, a `unit` it can see (with the unit as `by`), something
     * it could not see (`unseen`), or `none` when the record names nothing.
     * @return array<string,mixed>
     */
    private function bounce(int $side, UnitResult $r, ?Event $event): array
    {
        if (($r->detail['standoff'] ?? false) === true) {
            return ['against' => 'standoff'];
        }
        $blocker = $event === null ? null : ($event->units[1] ?? null);
        if ($blocker === null) {
            return ['against' => 'none'];
        }
        $by = $this->party($side, $blocker);
        return $by === null ? ['against' => 'unseen'] : ['against' => $by['own'] ? 'own' : 'unit', 'by' => $by];
    }

    // ------------------------------------------------------------------ the rest of the board

    /**
     * The events the side can see, and the counts of them.
     * @return array{0:list<array<string,mixed>>, 1:array{moved:int, bounced:int, dislodged:int, destroyed:int}}
     */
    private function seen(int $side): array
    {
        $listed = [];
        $summary = ['moved' => 0, 'bounced' => 0, 'dislodged' => 0, 'destroyed' => 0];
        foreach ($this->events as $e) {
            if ($e->kind === Event::VOID) {
                continue;   // a support that backed nothing is the supporter's own business
            }
            $a = $e->placeA !== null && $this->vision->saw($side, $e->placeA);
            $b = $e->placeB !== null && $this->vision->saw($side, $e->placeB);
            if (!$a && !$b && !in_array($side, $e->actors, true)) {
                continue;
            }
            $key = match ($e->kind) {
                Event::MOVE => 'moved',
                Event::BOUNCE, Event::STANDOFF => 'bounced',
                Event::DISLODGE => 'dislodged',
                Event::DESTROY => 'destroyed',
                default => null,
            };
            if ($key !== null) {
                $summary[$key]++;
            }
            $who = array_map(fn(int $u): ?array => $this->party($side, $u), $e->units);
            if (array_filter($who, static fn(?array $p): bool => $p === null || !$p['own']) === []) {
                continue;   // only the side's own units: its own orders tell it
            }
            $listed[] = ['kind' => $e->kind, 'place_a' => $a ? $e->placeA : null, 'place_b' => $b ? $e->placeB : null,
                'who' => $who, 'order' => $this->shownOrder($side, $e)];
        }
        return [$listed, $summary];
    }

    /**
     * The order behind an event, as `reports.reveal` lets the side see it: always its own; another side's only with `all`, or with
     * `seen` when the side saw the unit's place or the place it aimed at.
     * @return ?array<string,string>
     */
    private function shownOrder(int $side, Event $e): ?array
    {
        $unit = match ($e->kind) {
            Event::MOVE, Event::BOUNCE, Event::CUT, Event::VOID => $e->units[0] ?? null,
            Event::DISLODGE => $e->units[1] ?? null,
            default => null,
        };
        $r = $unit === null ? null : ($this->outcome->units[$unit] ?? null);
        if ($r === null) {
            return null;
        }
        if ($r->side !== $side) {
            if ($this->reveal === 'none') {
                return null;
            }
            $aimed = $r->applied['to'] ?? $r->applied['at'] ?? null;
            if ($this->reveal === 'seen' && !$this->vision->saw($side, $r->start) && ($aimed === null || !$this->vision->saw($side, $aimed))) {
                return null;
            }
        }
        return $r->applied;
    }

    /**
     * Where the units the side can see stand once the turn is over: all of its own, and the others whose place it sees now.
     * @return list<array<string,mixed>>
     */
    private function board(int $side): array
    {
        $out = [];
        foreach ($this->outcome->units as $id => $r) {
            if ($r->end === null || isset($this->gone[$id])) {
                continue;
            }
            $own = $r->side === $side;
            if (!$own && !$this->vision->sawAtEnd($side, $r->end)) {
                continue;
            }
            $row = ['place' => $r->end, 'side_id' => $r->side, 'side' => $this->sides[$r->side]['name'] ?? '',
                'type' => $this->before->units[$id]['type'], 'own' => $own];
            $out[] = $own ? $row + ['unit' => $id, 'name' => $this->names[$id] ?? null] : $row;
        }
        foreach ($this->made as $id => $c) {
            $own = $c['side'] === $side;
            if (!$own && !$this->vision->sawAtEnd($side, $c['place'])) {
                continue;
            }
            $row = ['place' => $c['place'], 'side_id' => $c['side'], 'side' => $this->sides[$c['side']]['name'] ?? '', 'type' => $c['type'], 'own' => $own];
            $out[] = $own ? $row + ['unit' => $id, 'name' => $this->names[$id] ?? null] : $row;
        }
        return $out;
    }

    /**
     * The units the settle hook gave the side or took from it, as the side always learns them, whatever the fog: the kind (`create` or
     * `remove`), the unit, its type and name and the place it was put on or left, the units taken away first (as the events are written).
     * @return list<array{kind:string, unit:int, type:string, name:?string, place:string}>
     */
    private function changes(int $side): array
    {
        $out = [];
        foreach ([[Event::REMOVE, $this->applied->removed], [Event::CREATE, $this->applied->created]] as [$kind, $units]) {
            foreach ($units as $u) {
                if ($u['side'] === $side) {
                    $out[] = ['kind' => $kind, 'unit' => $u['unit'], 'type' => $u['type'], 'name' => $this->names[$u['unit']] ?? null, 'place' => $u['place']];
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ what a side may name

    /**
     * A unit as the side may name it: its side, its type and whether it is the side's own. Null for a unit the side never saw, neither
     * where it started nor where it ended.
     * @return ?array{side_id:int, side:string, type:string, own:bool}
     */
    private function party(int $side, int $unit): ?array
    {
        $r = $this->outcome->units[$unit] ?? null;
        if ($r === null) {
            $c = $this->made[$unit] ?? null;
            if ($c === null) {
                return null;
            }
            $own = $c['side'] === $side;
            if (!$own && !$this->vision->saw($side, $c['place'])) {
                return null;
            }
            return ['side_id' => $c['side'], 'side' => $this->sides[$c['side']]['name'] ?? '', 'type' => $c['type'], 'own' => $own];
        }
        $own = $r->side === $side;
        if (!$own && !$this->vision->saw($side, $r->start) && ($r->end === null || !$this->vision->saw($side, $r->end))) {
            return null;
        }
        return ['side_id' => $r->side, 'side' => $this->sides[$r->side]['name'] ?? '', 'type' => $this->before->units[$unit]['type'], 'own' => $own];
    }

    /** A place, or null when the side did not see it. */
    private function placeSeen(int $side, string $place): ?string
    {
        return $this->vision->saw($side, $place) ? $place : null;
    }
}
