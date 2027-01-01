<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Core\Random;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Computer\OrdersStrategy;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;

require_once __DIR__ . '/CombatTest.php';

/**
 * The Orders family's built-in computer strategy on boards made by hand (no database): what it orders for each kind of situation, that
 * the orders it writes are ones the game takes (one for every unit, no two into one place, supports and fall-back places within reach),
 * that it reads only the board its side is shown, and how the personality, the difficulty, the ruleset's hints and a refused move change it.
 *
 * The board is the `orderstest` ruleset's 4 by 3 grid, columns 0 to 3 and rows 0 to 2:
 *
 *     0_0 plain   1_0 plain   2_0 hills   3_0 plain
 *     0_1 plain   1_1 lake    2_1 plain   3_1 plain
 *     0_2 plain   1_2 hills   2_2 plain   3_2 plain
 *
 * A footman (power 1) walks on plain and hills, a ship (power 1) on the lake, a tower (power 2) stays on its hill. The dice are fixed:
 * 0.0 means every chance is taken and no judgement is faulty, 0.7 and 1.0 mean the chances are passed up.
 */
final class OrdersStrategyTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $config = [];

    public function setUp(): void
    {
        $this->config = Rulesets::load('orderstest');
    }

    /**
     * A context for the side `north` (id 1) holding the units in $own, with the units of other sides in $foes.
     * @param list<array{0:int,1:string,2:string}> $own id, type and place of each of its units
     * @param list<array{0:string,1:string,2:int}> $foes place, type and side of each unit of another side that it can see
     * @param array<string,mixed> $changes sections of the ruleset to replace
     * @param list<array<string,mixed>> $orders the orders already written for the turn
     * @param list<string> $refused
     * @param list<array<string,mixed>> $rankings
     * @param array<string,int> $owners the side that holds each held place, as the map shows it
     * @param bool $graph whether the map is a graph: the same places and neighbours, but no middle to head for
     * @param array<string,list<string>> $orderPlaces the places the ruleset narrows each of its orders to, as the host's view gives them (none: the view has no such section)
     * @return array{0:OrdersStrategy, 1:ComputerContext}
     */
    private function board(array $own, array $foes = [], string $personality = 'builder', string $difficulty = 'normal', ?Random $random = null,
        array $changes = [], array $orders = [], array $refused = [], array $rankings = [], array $owners = [], bool $graph = false, array $orderPlaces = []): array
    {
        $config = array_replace($this->config, $changes);
        $ruleset = new ConfigOrdersRuleset($config);
        $types = $ruleset->unitTypes();
        $layout = array_map(static fn(string $row): array => explode(' ', $row), $config['map']['layout']);
        $adjacent = [];
        $terrain = [];
        foreach ($layout as $r => $row) {
            foreach ($row as $c => $t) {
                $terrain[$c . '_' . $r] = $t;
                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dc, $dr]) {
                    if (isset($layout[$r + $dr][$c + $dc])) {
                        $adjacent[$c . '_' . $r][] = ($c + $dc) . '_' . ($r + $dr);
                    }
                }
            }
        }
        $units = [];
        $on = [];
        foreach ($own as [$id, $type, $place]) {
            $reach = array_values(array_filter($adjacent[$place], static fn(string $q): bool => in_array($terrain[$q], $types[$type]['terrain'], true)));
            $units[] = ['unit_id' => $id, 'type' => $type, 'name' => null, 'place' => $place, 'power' => $types[$type]['power'],
                'can_move' => $types[$type]['moves'], 'moves' => $types[$type]['moves'] ? $reach : [], 'reach' => $reach];
            $on[$place][] = ['side' => 1, 'mine' => true, 'name' => ucfirst($type)];
        }
        foreach ($foes as [$place, $type, $side]) {
            $on[$place][] = ['side' => $side, 'mine' => false, 'name' => ucfirst($type), 'type' => $type];
        }
        $places = [];
        foreach ($terrain as $key => $t) {
            [$c, $r] = array_map('intval', explode('_', (string)$key));
            $places[(string)$key] = ['terrain' => $t, 'x' => $c, 'y' => $r, 'visible' => true, 'units' => $on[$key] ?? [], 'owner' => $owners[$key] ?? null];
        }
        $view = ['round' => ['round_id' => 1], 'turn' => ['turn_no' => 1, 'orders_open' => true, 'deadline' => 100000],
            'side' => ['side_id' => 1, 'name' => 'North', 'seat' => 'north', 'status' => 'active', 'score' => 0, 'rank' => 1, 'units' => $units,
                'orders' => $orders, 'side_orders' => []],
            'map' => ['kind' => $graph ? 'graph' : 'grid', 'width' => 4, 'height' => 3, 'places' => $places, 'adjacent' => $adjacent], 'rankings' => $rankings]
            + ($orderPlaces === [] ? [] : ['order_places' => $orderPlaces]);
        $actions = ['join' => ['name', 'seat'], 'set_order' => ['unit', 'type', 'to', 'at', 'from', 'retreat'], 'clear_order' => ['unit'],
            'set_side_order' => ['type', 'place', 'extra', 'slot'], 'clear_side_order' => ['slot']];
        $context = new ComputerContext(7, $personality, $difficulty, $view, $actions, 1000, 0, 0, $refused, $random ?? new FixedRandom([], 0.0),
            static fn(): array => []);
        return [new OrdersStrategy($ruleset), $context];
    }

    /**
     * What the moves order, by unit: the order's parameters.
     * @param list<ComputerMove> $moves
     * @return array<int,array<string,mixed>>
     */
    private static function orders(array $moves): array
    {
        $out = [];
        foreach ($moves as $m) {
            if ($m->action === 'set_order') {
                $out[(int)$m->params['unit']] = $m->params;
            }
        }
        return $out;
    }

    /** The orders as the game would show them back to the side next turn (what a later wake reads). @param list<ComputerMove> $moves @return list<array<string,mixed>> */
    private static function written(array $moves): array
    {
        return array_values(array_map(static fn(array $p): array => ['unit' => $p['unit'], 'type' => $p['type'], 'to' => $p['to'] ?? null,
            'at' => $p['at'] ?? null, 'from' => $p['from'] ?? null, 'retreat' => $p['retreat'] ?? []], self::orders($moves)));
    }

    /** The board of the attack tests: two footmen next to a rival footman on 3_1, and a tower beside them. @return list<array{0:int,1:string,2:string}> */
    private static function attackers(): array
    {
        return [[11, 'footman', '2_1'], [12, 'footman', '3_0'], [13, 'tower', '2_0']];
    }

    // ------------------------------------------------------------------ attacks and supports

    public function testItAttacksAWeakRivalAndBacksItsOwnAttack(): void
    {
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]]);
        $orders = self::orders($strategy->decide($c));
        $this->assertSame(3, count($orders), 'every unit has an order');
        $this->assertSame(['unit' => 11, 'type' => 'move', 'to' => '3_1', 'retreat' => ['2_2']], $orders[11], 'the footman beside it goes in');
        $this->assertSame(['unit' => 12, 'type' => 'support', 'to' => '3_1', 'from' => '2_1'], $orders[12], 'and the other footman backs the attack');
        $this->assertSame('hold', $orders[13]['type'], 'the tower cannot move and holds');
    }

    public function testItDoesNotAttackAStrongerRivalAlone(): void
    {
        [$strategy, $c] = $this->board([[11, 'footman', '2_1']], [['2_0', 'tower', 2]]);
        $orders = self::orders($strategy->decide($c));
        $this->assertSame('hold', $orders[11]['type'], 'one footman against a tower holds');
        $this->assertSame(null, $orders[11]['to'] ?? null);
    }

    public function testItAttacksNothingWhereSupportIsOffAndTheForceIsNotEnough(): void
    {
        $changes = ['orders' => ['support' => ['enabled' => false, 'foreign' => false]]];
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]], changes: $changes);
        foreach (self::orders($strategy->decide($c)) as $order) {
            $this->assertTrue($order['type'] !== 'support', 'no support order where support is off');
            $this->assertTrue(($order['to'] ?? null) !== '3_1', 'and no attack with the strength of one footman on an equal rival');
        }
    }

    public function testAHoldingUnitIsBackedByANeighbourWithNothingBetterToDo(): void
    {
        $own = [[21, 'footman', '2_1'], [22, 'footman', '2_0']];
        $foes = [['3_1', 'footman', 2], ['2_2', 'footman', 2]];
        [$strategy, $c] = $this->board($own, $foes, 'turtle', 'normal', new FixedRandom([], 0.7));
        $orders = self::orders($strategy->decide($c));
        $this->assertSame('hold', $orders[21]['type']);
        $this->assertSame(['type' => 'support', 'at' => '2_1'], ['type' => $orders[22]['type'], 'at' => $orders[22]['at'] ?? null],
            'the footman beside the threatened one backs its hold');
    }

    public function testNoSupportIsWrittenWhereTheRulesetHasNone(): void
    {
        $own = [[21, 'footman', '2_1'], [22, 'footman', '2_0']];
        $foes = [['3_1', 'footman', 2], ['2_2', 'footman', 2]];
        [$strategy, $c] = $this->board($own, $foes, 'turtle', 'normal', new FixedRandom([], 0.7), ['orders' => ['support' => ['enabled' => false, 'foreign' => false]]]);
        foreach (self::orders($strategy->decide($c)) as $order) {
            $this->assertTrue($order['type'] !== 'support');
        }
    }

    public function testASideThatIsNotLeadingBacksAWeakerSideAgainstTheLeaderWhereForeignSupportIsAllowed(): void
    {
        // the leader (side 3) stands next to a unit of side 2; a unit of ours is next to that one and has nothing better to do
        $own = [[31, 'footman', '1_2']];
        $foes = [['0_2', 'footman', 2], ['0_1', 'footman', 3]];
        $rank = [['rank' => 1, 'side_id' => 3, 'name' => 'Leader', 'score' => 30, 'units' => 3], ['rank' => 2, 'side_id' => 1, 'name' => 'North', 'score' => 10, 'units' => 1]];
        [$strategy, $c] = $this->board($own, $foes, 'trader', 'normal', new FixedRandom([], 0.0), rankings: $rank);
        $orders = self::orders($strategy->decide($c));
        $this->assertSame(['support', '0_2'], [$orders[31]['type'], $orders[31]['at'] ?? null], 'it backs the rival that the leader presses');

        [$strategy, $c] = $this->board($own, $foes, 'trader', 'normal', new FixedRandom([], 0.0), ['orders' => ['support' => ['enabled' => true, 'foreign' => false]]], rankings: $rank);
        $orders = self::orders($strategy->decide($c));
        $this->assertTrue(($orders[31]['at'] ?? null) !== '0_2', 'where a unit may back only its own side, it does not');
    }

    // ------------------------------------------------------------------ moving, holding and falling back

    public function testItWalksTowardGroundTheRulesetValues(): void
    {
        $own = [[41, 'footman', '0_0']];
        [$strategy, $c] = $this->board($own, [], 'builder', 'normal', new FixedRandom([], 0.0),
            ['computer' => ['values' => ['places' => ['3_2' => 8]]]]);
        $order = self::orders($strategy->decide($c))[41];
        $this->assertSame('move', $order['type']);
        $this->assertTrue(in_array($order['to'], ['0_1', '1_0'], true), 'a step toward the far corner');

        [$strategy, $c] = $this->board($own, [], 'builder', 'normal', new FixedRandom([], 0.0));
        $this->assertSame('hold', self::orders($strategy->decide($c))[41]['type'], 'with nothing to head for it holds');
    }

    public function testItDoesNotStepOntoAPlaceAFoeCouldTakeFromIt(): void
    {
        // the only way forward is the plain place beside two rivals' footmen; a careful footman stays where it is
        $own = [[51, 'footman', '0_0']];
        [$strategy, $c] = $this->board($own, [['0_2', 'footman', 2], ['1_1', 'ship', 2], ['0_1', 'footman', 2]],
            'builder', 'hard', new FixedRandom([], 0.0), ['computer' => ['values' => ['places' => ['3_2' => 8]]]]);
        $order = self::orders($strategy->decide($c))[51];
        $this->assertTrue(($order['to'] ?? null) !== '0_1', 'it never walks into the place a rival already holds');
    }

    public function testEachOrderListsTheSafestPlacesItWouldFallBackTo(): void
    {
        $own = [[61, 'footman', '2_2']];
        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'hard', new FixedRandom([], 0.7));
        $order = self::orders($strategy->decide($c))[61];
        $this->assertSame('hold', $order['type']);
        $this->assertSame('1_2', $order['retreat'][0], 'the hills away from the rival come first, then the places next to it');
        $this->assertTrue(count($order['retreat']) <= 3 && count($order['retreat']) === count(array_unique($order['retreat'])));

        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'easy', new FixedRandom([], 0.7));
        $this->assertSame(1, count(self::orders($strategy->decide($c))[61]['retreat']), 'a casual player lists a single place');

        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'hard', new FixedRandom([], 0.7), ['resolution' => ['dislodged' => 'destroy']]);
        $this->assertTrue(!isset(self::orders($strategy->decide($c))[61]['retreat']), 'where a pushed-out unit is destroyed there are no places to list');
    }

    public function testTwoUnitsStandingNextToEachOtherDoNotListTheSameFirstPlace(): void
    {
        $own = [[71, 'footman', '2_2'], [72, 'footman', '3_2']];
        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'hard', new FixedRandom([], 0.7));
        $orders = self::orders($strategy->decide($c));
        $this->assertTrue(($orders[71]['retreat'][0] ?? '') !== ($orders[72]['retreat'][0] ?? ''), 'the first choices are spread');
    }

    // ------------------------------------------------------------------ graph maps, held ground, and backing an attack

    public function testOnAGraphWithNoValuesEveryPersonalityStillLeavesHome(): void
    {
        foreach (['builder', 'trader', 'turtle', 'raider'] as $personality) {
            [$strategy, $c] = $this->board([[41, 'footman', '0_0']], [], $personality, 'normal', new FixedRandom([], 0.0), graph: true);
            $order = self::orders($strategy->decide($c))[41];
            $this->assertSame('move', $order['type'], "$personality heads for the most connected place of the graph");
            $this->assertTrue(in_array($order['to'], ['0_1', '1_0'], true), "$personality takes a step toward it");
        }
        // the most connected place of this board for a footman is 2_1 (the lake is closed to it), so a unit on it has nowhere better to go
        [$strategy, $c] = $this->board([[42, 'footman', '2_1']], [], 'builder', 'normal', new FixedRandom([], 0.0), graph: true);
        $this->assertSame('hold', self::orders($strategy->decide($c))[42]['type'], 'a unit already on it stays');
        // a grid has a middle of its own and keeps using it: here it is the lake, which a footman cannot enter, so nothing pulls the unit
        [$strategy, $c] = $this->board([[41, 'footman', '0_0']], [], 'builder', 'normal', new FixedRandom([], 0.0));
        $this->assertSame('hold', self::orders($strategy->decide($c))[41]['type'], 'a grid is walked as before');
    }

    public function testWhereHoldersAreShownTheNearestPlaceNobodyOfTheSideHoldsIsAGoal(): void
    {
        // it holds 0_0, 1_0 and 0_1 and stands on 1_0: the places around it that it does not hold pull it outward
        $owners = ['0_0' => 1, '1_0' => 1, '0_1' => 1];
        [$strategy, $c] = $this->board([[43, 'footman', '1_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), owners: $owners, graph: true);
        $order = self::orders($strategy->decide($c))[43];
        $this->assertSame(['move', '2_0'], [$order['type'], $order['to'] ?? null], 'the only way on from where it stands that it does not hold');
    }

    public function testAHeldValuedPlaceIsNotSomewhereToGoButAnUnheldOneIs(): void
    {
        $hint = ['computer' => ['values' => ['places' => ['0_0' => 8, '3_2' => 8]]]];
        // the unit is next to its own valued place and far from the other, which nobody holds: it heads for the other
        [$strategy, $c] = $this->board([[44, 'footman', '1_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['0_0' => 1]);
        $order = self::orders($strategy->decide($c))[44];
        $this->assertSame(['move', '2_0'], [$order['type'], $order['to'] ?? null], 'it does not step onto ground it holds already');

        // the same board with nobody holding 0_0 (and no holders shown at all) is the old one: it goes and stands on it
        [$strategy, $c] = $this->board([[44, 'footman', '1_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), $hint);
        $order = self::orders($strategy->decide($c))[44];
        $this->assertSame(['move', '0_0'], [$order['type'], $order['to'] ?? null], 'unheld valued ground is a goal');
        [$strategy, $c] = $this->board([[44, 'footman', '1_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['0_0' => 2]);
        $this->assertSame('0_0', self::orders($strategy->decide($c))[44]['to'] ?? null, 'and so is valued ground a rival holds');

        // a unit standing on valued ground it holds is not frozen there by it
        [$strategy, $c] = $this->board([[45, 'footman', '0_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['0_0' => 1]);
        $this->assertSame('move', self::orders($strategy->decide($c))[45]['type'], 'a unit on its own valued place goes for the one it does not hold');
        // while one standing on valued ground nobody holds yet stays to take it
        [$strategy, $c] = $this->board([[45, 'footman', '0_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['1_0' => 1]);
        $this->assertSame('hold', self::orders($strategy->decide($c))[45]['type'], 'a unit on valued ground that is not held yet stays on it');
    }

    public function testAHeldValuedPlaceUnderThreatIsDefended(): void
    {
        $hint = ['computer' => ['values' => ['places' => ['0_0' => 8, '3_2' => 8]]]];
        // a rival footman beside 0_0: the unit standing on it stays, though the other valued place is free to take
        [$strategy, $c] = $this->board([[46, 'footman', '0_0']], [['0_1', 'footman', 2]], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['0_0' => 1]);
        $this->assertSame('hold', self::orders($strategy->decide($c))[46]['type'], 'it stays on the place it holds while a rival is beside it');

        // an empty place it holds, with a rival beside it: the unit next to it goes in to hold it
        [$strategy, $c] = $this->board([[46, 'footman', '1_0']], [['0_1', 'footman', 2]], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['0_0' => 1]);
        $order = self::orders($strategy->decide($c))[46];
        $this->assertSame(['move', '0_0'], [$order['type'], $order['to'] ?? null], 'it goes to defend the held place');

        // with no rival near, the same place is left alone
        [$strategy, $c] = $this->board([[46, 'footman', '1_0']], [], 'builder', 'normal', new FixedRandom([], 0.0), $hint, owners: ['0_0' => 1]);
        $this->assertSame('2_0', self::orders($strategy->decide($c))[46]['to'] ?? null, 'and it heads for the other valued place');
    }

    public function testUnitsThatOnlyHoldBackTheAttackOfTheirSide(): void
    {
        // two footmen beside the rival on 3_1 besides the striker; one is enough for the attack, and the other has nothing to do
        $own = [[11, 'footman', '2_1'], [12, 'footman', '3_0'], [14, 'footman', '3_2']];
        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'raider', 'easy', new FixedRandom([], 0.0));
        $orders = self::orders($strategy->decide($c));
        $this->assertSame(['move', '3_1'], [$orders[11]['type'], $orders[11]['to'] ?? null], 'the attack goes in');
        foreach ([12, 14] as $unit) {
            $this->assertSame(['support', '3_1', '2_1'], [$orders[$unit]['type'], $orders[$unit]['to'] ?? null, $orders[$unit]['from'] ?? null], "unit $unit backs it");
        }

        // a unit with a rival beside it that could cut its support stays out (a careful player)
        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2], ['2_2', 'footman', 3]], 'raider', 'hard', new FixedRandom([], 0.0));
        $orders = self::orders($strategy->decide($c));
        $this->assertTrue(($orders[14]['to'] ?? null) !== '3_1' || $orders[14]['type'] !== 'support', 'a unit another rival could attack does not lend its support');

        // a player of the personality that seldom rallies, with the dice against it (the first die lets the attack go in), leaves the spare unit holding
        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'easy', new FixedRandom([0.0], 0.3));
        $orders = self::orders($strategy->decide($c));
        $this->assertSame('hold', $orders[14]['type'], 'a unit that does not feel like it holds');
    }

    public function testItMountsOneStrongAttackAndBacksItWithTheRest(): void
    {
        // three footmen next to two rivals: two of them can win one attack, and the third cannot win another by itself
        $own = [[11, 'footman', '2_1'], [12, 'footman', '3_2'], [13, 'footman', '3_0']];
        $foes = [['3_1', 'footman', 2], ['2_2', 'footman', 3]];
        $foeAt = ['3_1', '2_2'];
        $mounted = 0;
        foreach (['easy', 'normal', 'hard'] as $difficulty) {
            for ($seed = 1; $seed <= 40; $seed++) {
                [$strategy, $c] = $this->board($own, $foes, 'raider', $difficulty, new SeededRandom($seed));
                $orders = self::orders($strategy->decide($c));
                $attacks = array_filter($orders, static fn(array $o): bool => $o['type'] === 'move' && in_array($o['to'], $foeAt, true));
                $this->assertTrue(count($attacks) <= 1, "$difficulty/$seed: one attack at a time, not several short-handed ones");
                $mounted += count($attacks);
            }
        }
        $this->assertTrue($mounted > 0, 'and it does attack');
    }

    // ------------------------------------------------------------------ what it sees, and what it keeps

    public function testItWritesNothingWhenOrdersAreLockedOrTheSideIsOut(): void
    {
        [$strategy, $c] = $this->board(self::attackers());
        $view = $c->view;
        $view['turn']['orders_open'] = false;
        $locked = new ComputerContext(7, 'builder', 'normal', $view, $c->actions, 1000, 0, 0, [], new FixedRandom([], 0.0), static fn(): array => []);
        $this->assertSame([], $strategy->decide($locked), 'after the lock there is nothing to write');

        $view = $c->view;
        $view['side']['status'] = 'out';
        $out = new ComputerContext(7, 'builder', 'normal', $view, $c->actions, 1000, 0, 0, [], new FixedRandom([], 0.0), static fn(): array => []);
        $this->assertSame([], $strategy->decide($out), 'and a side that is out of play gives none');

        $view = $c->view;
        $view['side'] = null;
        $none = new ComputerContext(7, 'builder', 'normal', $view, $c->actions, 1000, 0, 0, [], new FixedRandom([], 0.0), static fn(): array => []);
        $this->assertSame([], $strategy->decide($none), 'nor does a player with no side');
    }

    public function testItReadsNothingButTheBoardItIsShown(): void
    {
        // a rival unit that is not in the view cannot move the plan: the same board with and without a foe far from the units gives equal orders
        $own = [[81, 'footman', '0_0']];
        [$strategy, $c] = $this->board($own, [], 'raider', 'normal', new FixedRandom([], 0.3));
        $alone = self::orders($strategy->decide($c));
        [$strategy, $c] = $this->board($own, [], 'raider', 'normal', new FixedRandom([], 0.3));
        $view = $c->view;
        unset($view['rankings']);
        $same = new ComputerContext(7, 'raider', 'normal', $view, $c->actions, 1000, 0, 0, [], new FixedRandom([], 0.3), static fn(): array => []);
        $this->assertSame($alone, self::orders($strategy->decide($same)), 'the same view gives the same orders');
    }

    public function testOrdersAlreadyWrittenAreKeptAndOnlyGapsAreFilled(): void
    {
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]]);
        $first = $strategy->decide($c);
        $this->assertSame(3, count($first));
        [$strategy, $again] = $this->board(self::attackers(), [['3_1', 'footman', 2]], orders: self::written($first));
        $this->assertSame([], $strategy->decide($again), 'with an order for every unit a later wake has nothing to add');

        $partial = array_values(array_filter(self::written($first), static fn(array $o): bool => $o['unit'] !== 13));
        [$strategy, $gap] = $this->board(self::attackers(), [['3_1', 'footman', 2]], orders: $partial);
        $filled = self::orders($strategy->decide($gap));
        $this->assertSame([13], array_keys($filled), 'only the unit with no order gets one');
    }

    public function testAMoveRefusedEarlierInTheSessionIsNotAskedForAgain(): void
    {
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]]);
        $moves = $strategy->decide($c);
        $first = self::orders($moves);
        $this->assertSame('move', $first[11]['type']);
        $refused = array_values(array_filter($moves, static fn(ComputerMove $m): bool => $m->params['unit'] === 11))[0]->signature();
        [$strategy, $again] = $this->board(self::attackers(), [['3_1', 'footman', 2]], refused: [$refused]);
        $second = self::orders($strategy->decide($again));
        $this->assertSame('hold', $second[11]['type'], 'the refused footman holds instead');
        $this->assertSame('hold', $second[12]['type'], 'and the unit that was to back the move holds with it');
        foreach ($strategy->decide($again) as $move) {
            $this->assertFalse($again->wasRefused($move), 'no move it asks for was refused already');
        }
    }

    public function testARefusedOrderIsStillRefusedWhenItsFallBackPlacesChange(): void
    {
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]]);
        $first = $strategy->decide($c);
        $move = array_values(array_filter($first, static fn(ComputerMove $m): bool => $m->params['unit'] === 11))[0];
        $this->assertTrue(isset($move->params['retreat']), 'the order lists places to fall back to');

        // the same order with other places listed is the order that was refused, so it is not asked for again
        $other = new ComputerMove('set_order', ['retreat' => ['0_2']] + $move->params, $move->note, $move->loose);
        $this->assertSame($move->signature(), $other->signature());
        [, $again] = $this->board(self::attackers(), [['3_1', 'footman', 2]], refused: [$move->signature()]);
        $this->assertTrue($again->wasRefused($other), 'the refusal covers the order whatever places it lists');
        $this->assertFalse($again->wasRefused(new ComputerMove('set_order', ['to' => '2_2'] + $move->params, '', $move->loose)), 'but not another order');

        // a move that names nothing loose still compares every parameter, as the empire family's moves do
        $this->assertTrue((new ComputerMove('act', ['a' => 1]))->signature() !== (new ComputerMove('act', ['a' => 2]))->signature());
        $this->assertSame(['retreat'], $move->loose);
    }

    public function testOnlyAHoldAMoveAndASupportListPlacesToFallBackTo(): void
    {
        $own = [[91, 'footman', '2_2'], [92, 'footman', '3_2']];
        $extra = ['orders' => ['support' => ['enabled' => true, 'foreign' => true],
            'extra' => [['type' => 'muster', 'scope' => 'side', 'place' => 'required', 'per_turn' => 2], ['type' => 'raise', 'scope' => 'unit']]]];
        $hint = ['computer' => ['orders' => ['raise' => ['weight' => 10, 'place' => 'none']]]];
        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'hard', new FixedRandom([], 0.0), $extra + $hint);
        $orders = self::orders($strategy->decide($c));
        $this->assertSame(['raise'], array_values(array_unique(array_map(static fn(array $o): string => $o['type'], $orders))),
            'both units carry out the ruleset\'s own order');
        foreach ($orders as $o) {
            $this->assertTrue(!isset($o['retreat']), 'which takes no fall-back places');
        }

        [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'hard', new FixedRandom([], 0.7));
        $standard = self::orders($strategy->decide($c));
        foreach ($standard as $o) {
            $this->assertTrue(in_array($o['type'], ['hold', 'move', 'support'], true), 'the units give standard orders now');
        }
        $this->assertTrue(isset($standard[91]['retreat']), 'and a standard order lists places');
    }

    // ------------------------------------------------------------------ the ruleset's own orders

    public function testASideOrderIsGivenOnlyWhereTheRulesetsHintsSayHow(): void
    {
        $own = [[91, 'footman', '0_0'], [92, 'tower', '2_0']];
        [$strategy, $c] = $this->board($own);
        $none = array_filter($strategy->decide($c), static fn(ComputerMove $m): bool => $m->action === 'set_side_order');
        $this->assertSame([], array_values($none), 'with no hint a side order is never given');

        $hint = static fn(array $h): array => ['computer' => ['orders' => ['muster' => $h]]];
        [$strategy, $c] = $this->board($own, changes: $hint(['weight' => 10, 'place' => 'own']));
        $given = array_values(array_filter($strategy->decide($c), static fn(ComputerMove $m): bool => $m->action === 'set_side_order'));
        $this->assertSame(2, count($given), 'a muster is given for each of the two slots a turn allows');
        foreach ($given as $i => $move) {
            $this->assertSame(['muster', $i + 1], [$move->params['type'], $move->params['slot']]);
            $this->assertTrue(in_array($move->params['place'], ['0_0', '2_0'], true), 'at a place of its own');
        }

        [$strategy, $c] = $this->board($own, changes: $hint(['weight' => 10, 'never' => true]));
        $this->assertSame([], array_values(array_filter($strategy->decide($c), static fn(ComputerMove $m): bool => $m->action === 'set_side_order')),
            '`never` keeps it out');
        [$strategy, $c] = $this->board($own, changes: $hint(['weight' => 0]));
        $this->assertSame([], array_values(array_filter($strategy->decide($c), static fn(ComputerMove $m): bool => $m->action === 'set_side_order')),
            'a weight of 0 does too');
    }

    public function testAnOrderOfAUnitIsGivenOnlyWithAPlaceItsTypeTakes(): void
    {
        $own = [[91, 'footman', '2_2'], [92, 'footman', '3_2']];
        $foes = [['3_1', 'footman', 2]];
        $given = function (array $hint) use ($own, $foes): array {
            [$strategy, $c] = $this->board($own, $foes, 'turtle', 'hard', new FixedRandom([], 0.0), ['computer' => ['orders' => $hint]]);
            return self::orders($strategy->decide($c));
        };

        // `disband` takes no place, so the hint's place is left out of what is written
        foreach ($given(['disband' => ['weight' => 10, 'place' => 'frontier']]) as $o) {
            $this->assertSame('disband', $o['type']);
            $this->assertFalse(isset($o['to']), 'a place the type does not take is never written');
        }
        // `recall` may name any place, and has to name one: with no place to aim at, it is not given
        foreach ($given(['recall' => ['weight' => 10, 'place' => 'own']]) as $id => $o) {
            $this->assertSame(['recall', $own[$id === 91 ? 0 : 1][2]], [$o['type'], $o['to']]);
        }
        foreach ($given(['recall' => ['weight' => 10, 'place' => 'none']]) as $o) {
            $this->assertTrue($o['type'] !== 'recall', 'a type that needs a place is not given with none to name');
        }
        // `rally` names a place next to the unit: the unit's own place is no such place, and a rival next to one unit is
        foreach ($given(['rally' => ['weight' => 10, 'place' => 'own']]) as $o) {
            $this->assertTrue($o['type'] !== 'rally', 'a place that is not next to the unit is not written');
        }
        $rally = $given(['rally' => ['weight' => 10, 'place' => 'rival']]);
        $this->assertSame(['rally', '3_1'], [$rally[92]['type'], $rally[92]['to'] ?? null], 'the unit beside the rival aims at it');
        $this->assertTrue($rally[91]['type'] !== 'rally', 'the one two steps away cannot');
    }

    public function testAnOrderNamesOnlyAPlaceTheRulesetNarrowsItTo(): void
    {
        $own = [[91, 'footman', '2_2'], [92, 'footman', '3_2']];
        $given = function (array $hint, array $narrowed) use ($own): array {
            [$strategy, $c] = $this->board($own, [['3_1', 'footman', 2]], 'turtle', 'hard', new FixedRandom([], 0.0), ['computer' => ['orders' => $hint]],
                orderPlaces: $narrowed);
            return self::orders($strategy->decide($c));
        };
        $recall = ['recall' => ['weight' => 10, 'place' => 'own']];

        // with no list, or a list that has the place it aims at, it goes where it would have gone
        foreach ($given($recall, []) as $id => $o) {
            $this->assertSame(['recall', $own[$id === 91 ? 0 : 1][2]], [$o['type'], $o['to']]);
        }
        foreach ($given($recall, ['recall' => ['2_2', '3_2', '0_0']]) as $id => $o) {
            $this->assertSame(['recall', $own[$id === 91 ? 0 : 1][2]], [$o['type'], $o['to']], 'its own place is on the list');
        }
        // a list that leaves out the places it aims at sends the order to the nearest place on it
        foreach ($given($recall, ['recall' => ['0_0', '1_0', '2_1']]) as $o) {
            $this->assertSame(['recall', '2_1'], [$o['type'], $o['to']], 'the listed place nearest its units');
        }
        // an empty list leaves the order nowhere to go, so it is not given
        foreach ($given($recall, ['recall' => []]) as $o) {
            $this->assertTrue($o['type'] !== 'recall', 'a type that needs a place is not given with none on its list');
        }
        // an order of the side's own is narrowed the same way, and of the listed places the one the ruleset values most is taken first
        $muster = static fn(array $moves): array => array_values(array_filter($moves, static fn(ComputerMove $m): bool => $m->action === 'set_side_order'));
        $hint = ['orders' => ['muster' => ['weight' => 10, 'place' => 'valued']], 'values' => ['places' => ['0_0' => 9, '1_0' => 5], 'terrain' => []]];
        [$strategy, $c] = $this->board($own, [], 'turtle', 'hard', new FixedRandom([], 0.0), ['computer' => $hint], orderPlaces: ['muster' => ['2_1', '1_0']]);
        $moves = $muster($strategy->decide($c));
        $this->assertSame(2, count($moves), 'a muster for each slot');
        foreach ($moves as $m) {
            $this->assertSame('1_0', $m->params['place'], 'it aims at 0_0, which is not on the list, so it takes the listed place worth most');
        }
        [$strategy, $c] = $this->board($own, [], 'turtle', 'hard', new FixedRandom([], 0.0), ['computer' => $hint], orderPlaces: ['muster' => []]);
        $this->assertSame([], $muster($strategy->decide($c)), 'an order that has to name a place is not given with none on its list');
    }

    // ------------------------------------------------------------------ personality, difficulty, the dice

    public function testThePersonalityChangesWhatItDoes(): void
    {
        $dice = static fn(): FixedRandom => new FixedRandom([], 0.5);
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]], 'raider', 'normal', $dice());
        $raider = self::orders($strategy->decide($c));
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]], 'turtle', 'normal', $dice());
        $turtle = self::orders($strategy->decide($c));
        $this->assertSame('move', $raider[11]['type'], 'a raider goes in');
        $this->assertSame('hold', $turtle[11]['type'], 'a turtle waits');
    }

    public function testTheRulesetCanTurnAggressionDownForEveryoneOrForOnePersonality(): void
    {
        $dice = static fn(): FixedRandom => new FixedRandom([], 0.5);
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]], 'raider', 'normal', $dice(), ['computer' => ['aggression' => 0.0]]);
        $this->assertSame('hold', self::orders($strategy->decide($c))[11]['type'], 'no aggression, no attack');
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]], 'raider', 'normal', $dice(), ['computer' => ['personalities' => ['raider' => ['aggression' => 0.0]]]]);
        $this->assertSame('hold', self::orders($strategy->decide($c))[11]['type'], 'the same for one personality');
        [$strategy, $c] = $this->board(self::attackers(), [['3_1', 'footman', 2]], 'builder', 'normal', new FixedRandom([], 0.2), ['computer' => ['personalities' => ['raider' => ['aggression' => 0.0]]]]);
        $this->assertSame('move', self::orders($strategy->decide($c))[11]['type'], 'and the others are left alone');
    }

    public function testTheDifficultyChangesWhatItDoesAcrossManyRolls(): void
    {
        $differ = 0;
        for ($seed = 1; $seed <= 40; $seed++) {
            $own = [[21, 'footman', '0_0'], [22, 'footman', '0_2'], [23, 'footman', '3_2']];
            $hint = ['computer' => ['values' => ['places' => ['3_1' => 8]]]];
            [$easy, $c1] = $this->board($own, [['2_0', 'tower', 2]], 'builder', 'easy', new SeededRandom($seed), $hint);
            [$hard, $c2] = $this->board($own, [['2_0', 'tower', 2]], 'builder', 'hard', new SeededRandom($seed), $hint);
            $differ += self::orders($easy->decide($c1)) !== self::orders($hard->decide($c2)) ? 1 : 0;
        }
        $this->assertTrue($differ > 0, 'an easy player and a hard one do not play alike');
    }

    public function testTheSameDiceGiveTheSameOrders(): void
    {
        foreach ([3, 17] as $seed) {
            [$a, $c1] = $this->board($this->busy()[0], $this->busy()[1], 'raider', 'normal', new SeededRandom($seed));
            [$b, $c2] = $this->board($this->busy()[0], $this->busy()[1], 'raider', 'normal', new SeededRandom($seed));
            $this->assertSame(self::orders($a->decide($c1)), self::orders($b->decide($c2)), "seed $seed");
        }
    }

    /** A crowded board. @return array{0:list<array{0:int,1:string,2:string}>, 1:list<array{0:string,1:string,2:int}>} */
    private function busy(): array
    {
        return [
            [[21, 'footman', '0_0'], [22, 'footman', '3_0'], [23, 'tower', '2_0'], [24, 'ship', '1_1'], [25, 'footman', '0_2']],
            [['3_1', 'footman', 2], ['2_2', 'footman', 2], ['1_2', 'tower', 3], ['0_1', 'footman', 3], ['2_1', 'footman', 3]],
        ];
    }

    public function testEveryOrderItWritesIsOneTheGameTakesForAnyPersonalityDifficultyAndRoll(): void
    {
        [$own, $foes] = $this->busy();
        $places = ['21' => '0_0', '22' => '3_0', '23' => '2_0', '24' => '1_1', '25' => '0_2'];
        $foeAt = array_column($foes, 0);
        foreach (['builder', 'raider', 'trader', 'turtle'] as $personality) {
            foreach (['easy', 'normal', 'hard'] as $difficulty) {
                for ($seed = 1; $seed <= 12; $seed++) {
                    [$strategy, $c] = $this->board($own, $foes, $personality, $difficulty, new SeededRandom($seed * 7 + 1));
                    $moves = $strategy->decide($c);
                    $orders = self::orders($moves);
                    $label = "$personality/$difficulty/$seed";
                    $this->assertSame(5, count($orders), "$label: an order for every unit, once");
                    $this->assertSame(5, count($moves), "$label: and nothing else");
                    $goes = [];
                    foreach ($orders as $unit => $o) {
                        $r = $c->view['side']['units'];
                        $mine = array_values(array_filter($r, static fn(array $u): bool => $u['unit_id'] === $unit))[0];
                        if ($o['type'] === 'move') {
                            $this->assertTrue(in_array($o['to'], $mine['moves'], true), "$label: unit $unit moves only where it may");
                            $this->assertFalse(isset($goes[$o['to']]), "$label: two units never move into one place");
                            $goes[$o['to']] = $unit;
                        } elseif ($o['type'] === 'support') {
                            $this->assertTrue(isset($o['at']) !== (isset($o['to']) && isset($o['from'])), "$label: a support backs a hold or a move");
                            $this->assertTrue(in_array($o['at'] ?? $o['to'], $mine['reach'], true), "$label: unit $unit backs only a place next to it");
                        } else {
                            $this->assertSame('hold', $o['type']);
                        }
                        $list = $o['retreat'] ?? [];
                        $this->assertTrue(count($list) <= 3 && count($list) === count(array_unique($list)), "$label: a short list with no repeats");
                        foreach ($list as $q) {
                            $this->assertTrue(in_array($q, $mine['reach'], true), "$label: it falls back only to a place next to it");
                            $this->assertFalse(in_array($q, $foeAt, true), "$label: and not onto a rival it can see");
                        }
                    }
                    foreach ($orders as $unit => $o) {
                        if ($o['type'] === 'move') {
                            $holder = array_search($o['to'], $places, true);
                            $this->assertTrue($holder === false || ($orders[(int)$holder]['type'] ?? '') === 'move' || in_array($o['to'], $foeAt, true),
                                "$label: a move never goes into a place one of its own units holds");
                        }
                        if ($o['type'] === 'support' && isset($o['from'])) {
                            $mover = (int)array_search($o['from'], $places, true);
                            $this->assertSame(['move', $o['to']], [$orders[$mover]['type'] ?? '', $orders[$mover]['to'] ?? ''], "$label: a support backs a move that is written");
                        }
                    }
                    [$strategy, $later] = $this->board($own, $foes, $personality, $difficulty, new SeededRandom($seed * 7 + 1), orders: self::written($moves));
                    $this->assertSame([], $strategy->decide($later), "$label: a second wake with every order written adds nothing");
                }
            }
        }
        $this->assertSame(['builder', 'raider', 'trader', 'turtle'], OrdersStrategy::personalities());
        $this->assertSame([], array_diff(array_keys(OrdersStrategy::LLM_ACTIONS), ['set_order', 'clear_order', 'set_side_order', 'clear_side_order']));
    }
}
