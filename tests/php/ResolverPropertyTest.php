<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\MapTopology;
use RealmForge\Orders\Board;
use RealmForge\Orders\Order;
use RealmForge\Orders\Outcome;
use RealmForge\Orders\ResolveRules;
use RealmForge\Orders\Resolver;
use RealmForge\Orders\UnitResult;

require_once __DIR__ . '/ResolverCase.php';

/**
 * Property tests of the resolver over generated boards (docs/ORDERS_PLAN.md#the-cases-the-tests-must-cover, case 21): crowded boards on
 * grids, a hex map and a graph, with random sides, powers, terrain and orders, many of them supports that name something that is
 * really going on. They are generated from fixed seeds, so a failure repeats, and the message names the seed.
 *
 * For every board: nobody ends on a place twice, every unit has one result, the answer is the same for every permutation of the orders and
 * the units and every renumbering, every successful move is strictly stronger than each rival and than what it pushed out, and the
 * units that were pushed out and those that fell back are consistent with the moves that did it.
 */
final class ResolverPropertyTest extends ResolverCase
{
    private const BOARDS = 90;

    private const TYPES = [
        'foot' => ['moves' => true, 'terrain' => ['plain', 'hills']],
        'boat' => ['moves' => true, 'terrain' => ['lake']],
        'tower' => ['moves' => false, 'terrain' => ['plain', 'hills']],
        'any' => ['moves' => true, 'terrain' => ['plain', 'hills', 'lake']],
    ];

    public function testGridsWithFourNeighbours(): void
    {
        $this->check('grid4', 1);
    }

    public function testGridsWithEightNeighbours(): void
    {
        $this->check('grid8', 2);
    }

    public function testHexMaps(): void
    {
        $this->check('hex', 3);
    }

    public function testGraphs(): void
    {
        $this->check('graph', 4);
    }

    /** Resolve many generated boards of a kind, each with every rule set, and test them all. */
    private function check(string $kind, int $series): void
    {
        $dislodged = 0;
        $retreated = 0;
        $moved = 0;
        for ($i = 0; $i < self::BOARDS; $i++) {
            $seed = $series * 100000 + $i;
            mt_srand($seed);
            [$board, $orders] = $this->generate($kind);
            foreach ([new ResolveRules(), new ResolveRules(dislodged: 'retreat', retreatChoices: 3), new ResolveRules(foreign: false, dislodged: 'retreat', retreatChoices: 2)] as $n => $rules) {
                $label = "$kind seed $seed rules $n";
                $outcome = Resolver::resolve($board, $orders, $rules);
                $this->invariants($label, $board, $outcome);
                $this->rivals($label, $board, $outcome);
                $this->pushedOut($label, $board, $outcome, $rules);
                $this->sameForEveryOrder($label, $board, $orders, $rules, $outcome);
                foreach ($outcome->units as $r) {
                    $moved += $r->outcome === 'moved' ? 1 : 0;
                    $dislodged += $r->dislodged() ? 1 : 0;
                    $retreated += $r->outcome === 'retreated' ? 1 : 0;
                }
            }
        }
        // the generator reaches what it is there to test
        $this->assertTrue($moved > self::BOARDS * 3, "$kind: moves succeed ($moved)");
        $this->assertTrue($dislodged > 10, "$kind: units are pushed out ($dislodged)");
        $this->assertTrue($retreated > 0, "$kind: and some fall back ($retreated)");
    }

    // ------------------------------------------------------------------ the properties

    /**
     * Every move that succeeded is strictly stronger than the block of each rival aiming at the same place (nothing for the loser of
     * a head-to-head), and than what held the place it entered.
     */
    private function rivals(string $label, Board $board, Outcome $outcome): void
    {
        $at = $board->standing();
        foreach ($outcome->units as $id => $r) {
            if ($r->outcome !== 'moved') {
                continue;
            }
            $dest = $r->applied['to'];
            $push = $r->detail['push'];
            foreach ($outcome->units as $other => $o) {
                if ($other === $id || ($o->applied['to'] ?? null) !== $dest || $o->applied['type'] !== 'move') {
                    continue;
                }
                $this->assertTrue($push > $this->block($outcome, $at, $other), "$label: unit $id enters $dest with $push against unit $other");
            }
            $occupant = $at[$dest] ?? null;
            if ($occupant === null || $outcome->units[$occupant]->outcome === 'moved') {
                continue;
            }
            $them = $outcome->units[$occupant];
            $holds = $them->applied['type'] === 'move' && $them->applied['to'] === $r->start ? $them->detail['full'] : $this->holdOf($board, $occupant, $them);
            $this->assertTrue($push > $holds, "$label: unit $id pushes $push against $holds to dislodge unit $occupant");
            $this->assertTrue($them->dislodged() && $them->detail['dislodged_by'] === $id, "$label: unit $occupant is pushed out by unit $id");
        }
    }

    /** What stands in a place with, once the unit in it did not get away: its power and its supports, a mover's power alone. */
    private function holdOf(Board $board, int $unit, UnitResult $result): int
    {
        return $result->applied['type'] === 'move' ? $board->units[$unit]['power'] : $result->detail['strength'];
    }

    /**
     * How hard a move keeps others out of the place it aims at: its full strength, and nothing when it lost a head-to-head (the unit
     * it met moved into its place, and got in).
     * @param array<string,int> $at
     */
    private function block(Outcome $outcome, array $at, int $mover): int
    {
        $r = $outcome->units[$mover];
        $meets = $at[$r->applied['to']] ?? null;
        $lost = $meets !== null && $outcome->units[$meets]->applied['type'] === 'move' && ($outcome->units[$meets]->applied['to'] ?? null) === $r->start && $outcome->units[$meets]->outcome === 'moved';
        return $lost ? 0 : $r->detail['full'];
    }

    /** What became of the units that were pushed out agrees with the moves that pushed them and with the retreat rules. */
    private function pushedOut(string $label, Board $board, Outcome $outcome, ResolveRules $rules): void
    {
        foreach ($outcome->units as $id => $r) {
            if (!$r->dislodged()) {
                $this->assertTrue($r->outcome !== 'retreated' && $r->outcome !== 'destroyed', "$label: unit $id was not pushed out");
                continue;
            }
            $by = $outcome->units[$r->detail['dislodged_by']];
            $this->assertSame([UnitResult::MOVED, $r->start], [$by->outcome, $by->end], "$label: the attacker of unit $id is in its place");
            $this->assertTrue($r->detail['before'] !== 'moved', "$label: unit $id did not move");
            if ($r->end === null) {
                continue;
            }
            $this->assertSame('retreat', $rules->dislodged, "$label: nobody falls back when pushed-out units are destroyed");
            $this->assertTrue(in_array($r->end, $board->adjacent[$r->start], true) && $board->enters($board->units[$id]['type'], $r->end), "$label: unit $id fell back to a place it may enter, next to it");
            $this->assertTrue($r->end !== $by->start && !in_array($r->end, $outcome->standoffs, true), "$label: and not to a standoff or the attacker's place");
        }
    }

    /**
     * The same answer for the orders in another order, the units in another order, and the units renumbered.
     * @param list<Order> $orders
     */
    private function sameForEveryOrder(string $label, Board $board, array $orders, ResolveRules $rules, Outcome $outcome): void
    {
        $want = $this->signature($outcome, array_combine(array_keys($board->units), array_keys($board->units)));
        for ($i = 0; $i < 3; $i++) {
            $ids = array_keys($board->units);
            shuffle($ids);
            $map = array_combine($ids, array_map(static fn(int $n): int => $n * 7 + 3, range(1, count($ids))));   // renumbered
            shuffle($ids);
            $units = [];
            foreach ($ids as $id) {
                $units[$map[$id]] = $board->units[$id];
            }
            $moved = array_map(static fn(Order $o): Order => new Order($map[$o->unit], $o->type, $o->to, $o->at, $o->from, $o->retreat), $orders);
            shuffle($moved);
            $again = Resolver::resolve(new Board($board->terrain, $board->adjacent, $units, $board->types), $moved, $rules);
            $this->assertSame($want, $this->signature($again, array_flip($map)), "$label: permutation $i");
        }
    }

    /**
     * What a result says, with the unit ids it names put back.
     * @param array<int,int> $original numbering used => the original unit id
     * @return array<int,array<string,mixed>>
     */
    private function signature(Outcome $outcome, array $original): array
    {
        $out = [];
        foreach ($outcome->units as $id => $r) {
            $detail = $r->detail;
            foreach (['dislodged_by', 'cut_by'] as $key) {
                if (isset($detail[$key])) {
                    $detail[$key] = $original[$detail[$key]];
                }
            }
            ksort($detail);
            $out[$original[$id]] = [$r->end, $r->outcome, $r->reason, $r->applied, $detail];
        }
        ksort($out);
        return $out + ['standoffs' => [$outcome->standoffs]];
    }

    // ------------------------------------------------------------------ the generator

    /**
     * A crowded board and the orders its units were given.
     * @return array{0:Board, 1:list<Order>}
     */
    private function generate(string $kind): array
    {
        [$terrain, $adjacent] = $this->map($kind);
        $cells = array_keys($terrain);
        shuffle($cells);
        $count = (int)(count($cells) * mt_rand(40, 75) / 100);
        $units = [];
        for ($id = 1; $id <= $count; $id++) {
            $place = array_pop($cells);
            $type = $this->typeFor($terrain[$place]);
            $units[$id] = ['side' => mt_rand(1, 3), 'type' => $type, 'power' => mt_rand(1, 5) === 1 ? 2 : 1, 'place' => $place];
        }
        $board = new Board($terrain, $adjacent, $units, self::TYPES);
        return [$board, $this->orders($board)];
    }

    /** A kind of unit that may stand on the terrain. */
    private function typeFor(string $ground): string
    {
        if ($ground === 'lake') {
            return mt_rand(0, 1) === 1 ? 'boat' : 'any';
        }
        return ['foot', 'foot', 'foot', 'tower', 'any'][mt_rand(0, 4)];
    }

    /** @return array{0:array<string,string>, 1:array<string,list<string>>} the terrain and the neighbours of every place */
    private function map(string $kind): array
    {
        $places = [];
        $links = [];
        if ($kind === 'graph') {
            for ($i = 0; $i < 18; $i++) {
                $places[] = ['key' => "p$i", 'x' => 0, 'y' => 0];
            }
            for ($i = 1; $i < 18; $i++) {
                $links[] = ['a' => 'p' . mt_rand(0, $i - 1), 'b' => "p$i", 'weight' => 1];
            }
            for ($i = 0; $i < 10; $i++) {
                $a = mt_rand(0, 17);
                $b = mt_rand(0, 17);
                if ($a !== $b) {
                    $links[] = ['a' => "p$a", 'b' => "p$b", 'weight' => 1];
                }
            }
            $adjacency = MapTopology::adjacency('graph', 0, $places, $links);
        } else {
            $shape = $kind === 'hex' ? ['hex', 6] : ['grid', $kind === 'grid8' ? 8 : 4];
            for ($y = 0; $y < 5; $y++) {
                for ($x = 0; $x < 5; $x++) {
                    $places[] = ['key' => MapTopology::key($shape[0], $x, $y), 'x' => $x, 'y' => $y];
                }
            }
            $adjacency = MapTopology::adjacency($shape[0], $shape[1], $places, []);
        }
        $adjacent = [];
        $terrain = [];
        foreach ($adjacency as $place => $next) {
            $adjacent[(string)$place] = array_map('strval', array_keys($next));
            sort($adjacent[(string)$place], SORT_STRING);
            $terrain[(string)$place] = ['plain', 'plain', 'plain', 'hills', 'lake'][mt_rand(0, 4)];
        }
        return [$terrain, $adjacent];
    }

    /**
     * Orders for most of the units: holds, moves to a neighbour (now and then to a place that is no neighbour), supports of a hold at a
     * unit that does not move or of a move that is really given, and retreat lists. Some units are given no order.
     * @return list<Order>
     */
    private function orders(Board $board): array
    {
        $moves = [];
        $given = [];
        foreach ($board->ids() as $id) {
            $unit = $board->units[$id];
            $next = $board->adjacent[$unit['place']];
            $roll = mt_rand(1, 100);
            if ($roll <= 15 || $next === []) {
                continue;
            }
            if ($roll <= 30) {
                $given[$id] = Order::hold($id, $this->retreatList($next));
            } elseif ($roll <= 70) {
                $to = $next[mt_rand(0, count($next) - 1)];
                if (mt_rand(1, 12) === 1) {
                    $to = array_keys($board->terrain)[mt_rand(0, count($board->terrain) - 1)];
                }
                $moves[$id] = $to;
                $given[$id] = Order::move($id, $to, $this->retreatList($next));
            }
        }
        $at = $board->standing();
        foreach ($board->ids() as $id) {
            if (isset($given[$id]) || mt_rand(1, 100) > 60) {
                continue;
            }
            $order = $this->support($board, $id, $moves, $at);
            if ($order !== null) {
                $given[$id] = $order;
            }
        }
        return array_values($given);
    }

    /**
     * A support that names something going on next to the unit, when it can find one.
     * @param array<int,string> $moves mover => the place it was ordered to enter
     * @param array<string,int> $at
     */
    private function support(Board $board, int $id, array $moves, array $at): ?Order
    {
        $place = $board->units[$id]['place'];
        $next = $board->adjacent[$place];
        $goals = [];
        foreach ($moves as $mover => $to) {
            if ($mover !== $id && in_array($to, $next, true)) {
                $goals[] = Order::supportMove($id, $board->units[$mover]['place'], $to);
            }
        }
        foreach ($next as $n) {
            if (isset($at[$n]) && !isset($moves[$at[$n]])) {
                $goals[] = Order::supportHold($id, $n);
            }
        }
        if ($goals === [] || mt_rand(1, 10) === 1) {
            return $next === [] ? null : Order::supportHold($id, $next[mt_rand(0, count($next) - 1)]);
        }
        return $goals[mt_rand(0, count($goals) - 1)];
    }

    /**
     * @param list<string> $next
     * @return list<string> up to three of the places, or none
     */
    private function retreatList(array $next): array
    {
        if (mt_rand(1, 3) === 1) {
            return [];
        }
        $pool = $next;
        shuffle($pool);
        return array_slice($pool, 0, mt_rand(1, 3));
    }
}
