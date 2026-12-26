<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\MapTopology;
use RealmForge\Orders\Board;
use RealmForge\Orders\Order;
use RealmForge\Orders\Outcome;
use RealmForge\Orders\ResolveRules;
use RealmForge\Orders\Resolver;

/**
 * The common ground of the resolver tests (docs/ORDERS_PLAN.md#the-cases-the-tests-must-cover). The resolver has no database, so a case
 * is a few units on a few named places, with the orders they were given and where each should end up.
 *
 * A case names its places and which of them are next to each other (`edges`: "a-b b-c"), and play() lays it on every kind of map that can
 * hold it: a 4-neighbour grid, an 8-neighbour grid, a hex map and a graph of exactly those links. It finds the cells by searching for
 * places that are next to each other where the case needs it (and apart where it says so), so the same case runs on keys like `2_3`
 * and on a graph's names. On each one it runs the orders as given, in reverse, shuffled, and with the units renumbered the other way
 * round, and asks for the same answer every time.
 */
abstract class ResolverCase extends TestCase
{
    /** What a case may do with the places it names: the key of a name on the map it is being played on. */
    private const FOOT = ['moves' => true, 'terrain' => ['plain', 'hills', 'lake']];

    /** @var list<array{string,string,int,list<array{key:string,x:int,y:int}>}> */
    private static array $worlds = [];

    /**
     * Play a case on every map that can hold it and check the result against the expectations.
     * @param string $edges the places that must be next to each other, as "a-b b-c"; a name that is in no pair is a place on its own
     * @param array<int,array{0:int, 1:string, 2?:int, 3?:string}> $units unit id => [side, place, power (1), type ('foot')]
     * @param \Closure(\Closure(string):string):list<Order> $orders the orders, given a function that turns a place's name into its key
     * @param array<int,?string> $ends unit id => the name of the place it ends on (null when it is destroyed)
     * @param array<string,string> $terrain place name => terrain (the rest is `plain`)
     * @param array<string,array{moves:bool, terrain:list<string>}> $types unit types besides `foot`, which may do anything
     * @param list<array{string,string}> $apart places that must not be next to each other
     * @param ?\Closure(Outcome, \Closure(string):string):void $check further checks, with the map's key function
     * @return int how many maps the case was played on
     */
    protected function play(string $edges, array $units, \Closure $orders, array $ends, ?ResolveRules $rules = null,
        array $terrain = [], array $types = [], array $apart = [], ?\Closure $check = null): int
    {
        $pairs = [];
        $names = [];
        foreach (preg_split('/\s+/', trim($edges), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $parts = explode('-', $token);
            foreach ($parts as $name) {
                $names[$name] = true;
            }
            if (count($parts) === 2) {
                $pairs[] = [$parts[0], $parts[1]];
            }
        }
        foreach ($units as $unit) {
            $names[$unit[1]] = true;
        }
        foreach ($ends as $end) {
            if ($end !== null) {
                $names[$end] = true;
            }
        }
        $names = array_keys($names);
        $played = 0;
        foreach ($this->worlds($names, $pairs) as [$label, $adjacent]) {
            $key = $this->embed($names, $pairs, $apart, $adjacent);
            if ($key === null) {
                continue;
            }
            $played++;
            $this->playOn($label, $adjacent, $key, $units, $orders, $ends, $rules ?? new ResolveRules(), $terrain, $types, $check);
        }
        $this->assertTrue($played >= 2, 'the case fits on at least two kinds of map');
        return $played;
    }

    /**
     * @param array<string,list<string>> $adjacent
     * @param array<string,string> $key name => the key on this map
     * @param array<int,array{0:int, 1:string, 2?:int, 3?:string}> $units
     * @param array<int,?string> $ends
     * @param array<string,string> $terrain
     * @param array<string,array{moves:bool, terrain:list<string>}> $types
     * @param ?\Closure(Outcome, \Closure(string):string):void $check
     */
    private function playOn(string $label, array $adjacent, array $key, array $units, \Closure $orders, array $ends, ResolveRules $rules,
        array $terrain, array $types, ?\Closure $check): void
    {
        $name = static fn(string $n): string => $key[$n] ?? $n;
        $ground = array_fill_keys(array_keys($adjacent), 'plain');
        foreach ($terrain as $n => $kind) {
            $ground[$key[$n]] = $kind;
        }
        $given = $orders($name);
        $expected = [];
        foreach ($ends as $id => $end) {
            $expected[$id] = $end === null ? null : $key[$end];
        }
        $plain = null;
        foreach ($this->variants($units, $given) as [$how, $map, $variantUnits, $variantOrders]) {
            $on = [];
            foreach ($variantUnits as $id => $u) {
                $on[$id] = ['side' => $u[0], 'type' => $u[3] ?? 'foot', 'power' => $u[2] ?? 1, 'place' => $key[$u[1]]];
            }
            $board = new Board($ground, $adjacent, $on, ['foot' => self::FOOT] + $types);
            $outcome = Resolver::resolve($board, $variantOrders, $rules);
            $this->invariants("$label/$how", $board, $outcome);
            $back = array_flip($map);
            $seen = [];
            foreach ($outcome->units as $id => $r) {
                $seen[$back[$id]] = [$r->end, $r->outcome, $r->reason, $r->detail['support'] ?? null];
            }
            ksort($seen);
            if ($plain === null) {
                $plain = $seen;
                foreach ($expected as $id => $end) {
                    $this->assertSame($end, $seen[$id][0], "$label: unit $id ends");
                }
                if ($check !== null) {
                    $check($outcome, $name);
                }
            }
            $this->assertSame($plain, $seen, "$label/$how: the same answer");
        }
    }

    /**
     * The ways a case is played: as given, with the orders reversed, with orders and units shuffled three ways, and with the units
     * numbered the other way round (which changes the order every pass of the resolver visits them in).
     * @param array<int,array{0:int, 1:string, 2?:int, 3?:string}> $units
     * @param list<Order> $orders
     * @return list<array{string, array<int,int>, array<int,array{0:int, 1:string, 2?:int, 3?:string}>, list<Order>}>
     */
    private function variants(array $units, array $orders): array
    {
        $same = array_combine(array_keys($units), array_keys($units));
        $out = [['as given', $same, $units, $orders], ['reversed', $same, array_reverse($units, true), array_reverse($orders)]];
        mt_srand(2481);
        for ($i = 1; $i <= 3; $i++) {
            $ids = array_keys($units);
            shuffle($ids);
            $shuffled = [];
            foreach ($ids as $id) {
                $shuffled[$id] = $units[$id];
            }
            $o = $orders;
            shuffle($o);
            $out[] = ["shuffled $i", $same, $shuffled, $o];
        }
        $map = [];
        foreach (array_keys($units) as $id) {
            $map[$id] = 1000 - $id;
        }
        $renumbered = [];
        foreach ($units as $id => $u) {
            $renumbered[$map[$id]] = $u;
        }
        $out[] = ['renumbered', $map, $renumbered, array_map(static fn(Order $o): Order => new Order($map[$o->unit], $o->type, $o->to, $o->at, $o->from, $o->retreat), $orders)];
        return $out;
    }

    /** What must hold of every settled turn: one place for each unit still in play, and nobody stands where another stands. */
    protected function invariants(string $label, Board $board, Outcome $outcome): void
    {
        $this->assertSame($board->ids(), array_keys($outcome->units), "$label: a result for every unit");
        $places = [];
        foreach ($outcome->units as $id => $r) {
            $this->assertSame($board->units[$id]['place'], $r->start, "$label: unit $id starts where it stood");
            if ($r->end === null) {
                $this->assertTrue($r->dislodged(), "$label: only a unit that was pushed out is destroyed");
                $this->assertSame('destroyed', $r->outcome);
                continue;
            }
            $this->assertFalse(isset($places[$r->end]), "$label: two units on {$r->end}");
            $places[$r->end] = $id;
        }
        $this->assertSame(array_flip($places), $outcome->positions(), "$label: positions");
    }

    // ------------------------------------------------------------------ the maps

    /**
     * @param list<string> $names
     * @param list<array{string,string}> $pairs
     * @return list<array{0:string, 1:array<string,list<string>>}> a label and each place's neighbours, for every map
     */
    private function worlds(array $names, array $pairs): array
    {
        if (self::$worlds === []) {
            foreach ([['grid, 4 neighbours', 'grid', 4], ['grid, 8 neighbours', 'grid', 8], ['hex', 'hex', 6]] as [$label, $kind, $n]) {
                $places = [];
                for ($y = 0; $y < 5; $y++) {
                    for ($x = 0; $x < 5; $x++) {
                        $places[] = ['key' => MapTopology::key($kind, $x, $y), 'x' => $x, 'y' => $y];
                    }
                }
                self::$worlds[] = [$label, $kind, $n, $places];
            }
        }
        $out = [];
        foreach (self::$worlds as [$label, $kind, $n, $places]) {
            $out[] = [$label, self::sorted(MapTopology::adjacency($kind, $n, $places, []))];
        }
        $places = array_map(static fn(string $name): array => ['key' => $name, 'x' => 0, 'y' => 0], $names);
        $links = array_map(static fn(array $p): array => ['a' => $p[0], 'b' => $p[1], 'weight' => 1], $pairs);
        $out[] = ['graph', self::sorted(MapTopology::adjacency('graph', 0, $places, $links))];
        return $out;
    }

    /**
     * @param array<string,array<string,int>> $adjacency
     * @return array<string,list<string>>
     */
    private static function sorted(array $adjacency): array
    {
        $out = [];
        foreach ($adjacency as $place => $next) {
            $out[(string)$place] = array_map('strval', array_keys($next));
            sort($out[(string)$place], SORT_STRING);
        }
        return $out;
    }

    /**
     * Find a cell for each name so that the pairs are next to each other and the `apart` pairs are not; null when the map cannot hold it.
     * @param list<string> $names
     * @param list<array{string,string}> $pairs
     * @param list<array{string,string}> $apart
     * @param array<string,list<string>> $adjacent
     * @return ?array<string,string> name => key
     */
    private function embed(array $names, array $pairs, array $apart, array $adjacent): ?array
    {
        return $this->search($names, $pairs, $apart, $adjacent, array_keys($adjacent), []);
    }

    /**
     * @param list<string> $names the names still to place
     * @param list<array{string,string}> $pairs
     * @param list<array{string,string}> $apart
     * @param array<string,list<string>> $adjacent
     * @param list<string> $cells
     * @param array<string,string> $placed
     * @return ?array<string,string>
     */
    private function search(array $names, array $pairs, array $apart, array $adjacent, array $cells, array $placed): ?array
    {
        if (count($placed) === count($names)) {
            return $placed;
        }
        $name = $names[count($placed)];
        foreach ($cells as $cell) {
            if (in_array($cell, $placed, true) || !$this->fits($name, $cell, $pairs, $apart, $adjacent, $placed)) {
                continue;
            }
            $found = $this->search($names, $pairs, $apart, $adjacent, $cells, $placed + [$name => $cell]);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * @param list<array{string,string}> $pairs
     * @param list<array{string,string}> $apart
     * @param array<string,list<string>> $adjacent
     * @param array<string,string> $placed
     */
    private function fits(string $name, string $cell, array $pairs, array $apart, array $adjacent, array $placed): bool
    {
        foreach ([[$pairs, true], [$apart, false]] as [$list, $near]) {
            foreach ($list as [$a, $b]) {
                $other = $a === $name ? $b : ($b === $name ? $a : null);
                if ($other !== null && isset($placed[$other]) && in_array($placed[$other], $adjacent[$cell], true) !== $near) {
                    return false;
                }
            }
        }
        return true;
    }
}
