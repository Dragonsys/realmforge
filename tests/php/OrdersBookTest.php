<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Orders\OrderDraft;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * Sealed orders against a real database, with the clock fixed (docs/ORDERS_PLAN.md#units-and-orders): each shape of order, the
 * checks that only use what the writer could know and every refusal they give, one order per unit with only the latest kept, the
 * deadline and the lock on the turn's row, and a request with several orders that is all or none.
 *
 * The board is the one described in OrdersGameCase: north has footmen on 0_0 and 3_0, a tower on 2_0 and a ship on 1_1, south a
 * footman on 3_1 and a tower on 1_2.
 */
final class OrdersBookTest extends OrdersGameCase
{
    /** @var array{user:int, side:int, units:list<int>} */
    private array $north;
    /** @var array{user:int, side:int, units:list<int>} */
    private array $south;

    public function setUp(): void
    {
        parent::setUp();
        $this->seat();
    }

    private function seat(): void
    {
        $this->north = $this->join('north');
        $this->south = $this->join('south');
    }

    private function footA(): int
    {
        return $this->north['units'][0];   // 0_0
    }

    private function footB(): int
    {
        return $this->north['units'][1];   // 3_0
    }

    private function tower(): int
    {
        return $this->north['units'][2];   // 2_0, hills
    }

    private function ship(): int
    {
        return $this->north['units'][3];   // 1_1, the lake
    }

    /** @return list<array<string,mixed>> */
    private function put(OrderDraft ...$drafts): array
    {
        return $this->game->book->set($this->round, $this->north['side'], array_values($drafts));
    }

    private function rows(?int $side = null): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r' . ($side === null ? '' : ' AND side_id = :s'),
            ['r' => $this->round] + ($side === null ? [] : ['s' => $side]));
    }

    private function refuses(string $key, OrderDraft $draft, ?int $side = null): void
    {
        $before = $this->rows();
        $this->assertSame($key, $this->refusal(fn() => $this->game->book->set($this->round, $side ?? $this->north['side'], [$draft])));
        $this->assertSame($before, $this->rows(), "$key saves nothing");
    }

    // ------------------------------------------------------------------ the shapes of an order

    public function testAHoldAMoveAndTheTwoKindsOfSupportAreStoredAsWritten(): void
    {
        $this->clock->set(self::at(0, 9));
        $out = $this->put(
            new OrderDraft($this->footA(), 'hold'),
            new OrderDraft($this->footB(), 'move', to: '3_1', retreat: ['2_0']),
            new OrderDraft($this->tower(), 'hold'),
        );
        $this->assertSame(['unit' => $this->footA(), 'type' => 'hold', 'revision' => 1, 'updated_at' => self::at(0, 9)], $out[0]);
        $this->assertSame(['unit' => $this->footB(), 'type' => 'move', 'to' => '3_1', 'retreat' => ['2_0'], 'revision' => 1,
            'updated_at' => self::at(0, 9)], $out[1]);

        // a support of a hold at a neighbouring place, and a support of a move into one: the footman on 0_0 may name 1_0 and 0_1
        $hold = $this->put(new OrderDraft($this->footA(), 'support', at: '1_0'));
        $this->assertSame(['unit' => $this->footA(), 'type' => 'support', 'at' => '1_0', 'revision' => 2, 'updated_at' => self::at(0, 9)], $hold[0]);
        $move = $this->put(new OrderDraft($this->footA(), 'support', from: '2_0', to: '1_0'));
        $this->assertSame(['unit' => $this->footA(), 'type' => 'support', 'from' => '2_0', 'to' => '1_0', 'revision' => 3, 'updated_at' => self::at(0, 9)], $move[0]);

        $this->assertSame(
            ['support:1_0:2_0', 'move:3_1:', 'hold::'],
            array_map(static fn(array $r): string => "{$r['type']}:{$r['place']}:{$r['from_place']}", $this->db()->fetchAll(
                'SELECT type, place, from_place FROM ord_orders WHERE round_id = :r ORDER BY unit_id', ['r' => $this->round])));
    }

    public function testASupportMayNameAnyPlaceTheSupporterNeighboursWhoeverStandsThere(): void
    {
        // 3_1 holds south's footman, 2_0 north's own tower: neither is asked about
        $this->put(new OrderDraft($this->footB(), 'move', to: '3_1'));
        $this->put(new OrderDraft($this->footB(), 'support', at: '2_0'));
        $this->put(new OrderDraft($this->footB(), 'move', to: '2_0'));
        $this->assertSame(1, $this->rows($this->north['side']));
    }

    public function testOnlyTheLatestOrderOfAUnitIsKeptWithItsRevisionAndTime(): void
    {
        $this->clock->set(self::at(0, 9));
        $this->put(new OrderDraft($this->footA(), 'move', to: '1_0'));
        $this->clock->set(self::at(0, 10));
        $second = $this->put(new OrderDraft($this->footA(), 'hold'));
        $this->assertSame([2, self::at(0, 10)], [$second[0]['revision'], $second[0]['updated_at']]);
        $this->assertSame(1, $this->rows(), 'one order for the unit');
        $this->assertSame([$second[0]], $this->game->book->ofSide($this->round, 1, $this->north['side']));

        // the same order again is not a change: nothing moves on
        $this->clock->set(self::at(0, 11));
        $again = $this->put(new OrderDraft($this->footA(), 'hold'));
        $this->assertSame([2, self::at(0, 10)], [$again[0]['revision'], $again[0]['updated_at']]);
    }

    public function testNoOrderMeansHoldAndNothingIsStoredForIt(): void
    {
        $this->assertSame([], $this->game->book->ofSide($this->round, 1, $this->north['side']));
        $this->assertSame(0, $this->game->book->ordered($this->round, 1, $this->north['side']));
    }

    // ------------------------------------------------------------------ what the writer could know: every refusal

    public function testEveryRefusalKeyAndNothingIsSaved(): void
    {
        $a = $this->footA();
        $cases = [
            // the unit
            ['not_your_unit', new OrderDraft($this->south['units'][0], 'hold')],
            ['not_your_unit', new OrderDraft(999999, 'hold')],
            // the shape
            ['bad_order', new OrderDraft($a, 'dance')],
            ['bad_order', new OrderDraft($a, 'hold', to: '1_0')],
            ['bad_order', new OrderDraft($a, 'hold', at: '1_0')],
            ['bad_order', new OrderDraft($a, 'move')],
            ['bad_order', new OrderDraft($a, 'move', to: '1_0', at: '1_0')],
            ['bad_order', new OrderDraft($a, 'move', to: '1_0', from: '2_0')],
            ['bad_order', new OrderDraft($a, 'support')],
            ['bad_order', new OrderDraft($a, 'support', at: '1_0', to: '1_0')],
            ['bad_order', new OrderDraft($a, 'support', at: '1_0', from: '2_0')],
            ['bad_order', new OrderDraft($a, 'support', from: '2_0')],
            ['bad_order', new OrderDraft($a, 'support', to: '1_0')],
            ['bad_order', new OrderDraft($a, 'support', from: '1_0', to: '1_0')],
            ['bad_order', new OrderDraft($a, 'move', to: '1_0', retreat: ['0_1', '0_1'])],
            // the places
            ['bad_place', new OrderDraft($a, 'move', to: '9_9')],
            ['bad_place', new OrderDraft($a, 'move', to: 'nowhere')],
            ['bad_place', new OrderDraft($a, 'move', to: '0_0')],
            ['bad_place', new OrderDraft($a, 'support', at: '0_0')],
            ['bad_place', new OrderDraft($a, 'support', from: '0_0', to: '1_0')],
            ['bad_place', new OrderDraft($a, 'support', from: '9_9', to: '1_0')],
            ['bad_place', new OrderDraft($a, 'move', to: '1_0', retreat: ['7_7'])],
            ['not_adjacent', new OrderDraft($a, 'move', to: '2_0')],
            ['not_adjacent', new OrderDraft($a, 'move', to: '1_1')],   // diagonal on a four-neighbour grid
            ['not_adjacent', new OrderDraft($a, 'support', at: '3_2')],
            ['not_adjacent', new OrderDraft($a, 'support', from: '3_2', to: '1_0')],   // the mover must neighbour the place it enters
            ['not_adjacent', new OrderDraft($a, 'move', to: '1_0', retreat: ['3_0'])],
            // the terrain
            ['blocked_terrain', new OrderDraft($this->ship(), 'move', to: '1_0')],
            ['blocked_terrain', new OrderDraft($this->ship(), 'support', at: '0_1')],
        ];
        foreach ($cases as [$key, $draft]) {
            $this->refuses($key, $draft);
        }
    }

    public function testATerrainRefusalNamesTheTerrainTheUnitMayNotEnter(): void
    {
        $this->start(['map' => ['kind' => 'grid', 'terrain' => ['plain' => ['color' => '#9aa987'], 'lake' => ['color' => '#5b86a7', 'start' => false]],
            'layout' => ['plain plain lake', 'plain plain plain']]] + [
            'units' => ['footman' => ['terrain' => ['plain']]],
            'sides' => ['mode' => 'seats', 'seats' => ['north' => ['start' => ['1_0' => 'footman']]]],
        ]);
        $unit = $this->join('north')['units'][0];
        $side = (int)$this->db()->fetchValue('SELECT side_id FROM ord_sides WHERE round_id = :r', ['r' => $this->round]);
        $this->assertSame('blocked_terrain', $this->refusal(fn() => $this->game->book->set($this->round, $side, [new OrderDraft($unit, 'move', to: '2_0')])));
        $this->assertSame(1, count($this->game->book->set($this->round, $side, [new OrderDraft($unit, 'move', to: '1_1')])));
    }

    public function testAUnitThatDoesNotMoveMayNotBeOrderedToMoveButMayHold(): void
    {
        $this->refuses('cannot_move', new OrderDraft($this->tower(), 'move', to: '3_0'));
        $this->refuses('cannot_move', new OrderDraft($this->tower(), 'move', to: '1_0'), null);
        $this->assertSame(1, count($this->put(new OrderDraft($this->tower(), 'hold'))));
        // it stands on hills and a plain place is closed to its type, so it cannot support there either
        $this->refuses('blocked_terrain', new OrderDraft($this->tower(), 'support', at: '1_0'));
    }

    public function testSupportCanBeSwitchedOffByTheRuleset(): void
    {
        $this->start(['orders' => ['support' => ['enabled' => false]]]);
        $this->seat();
        $this->refuses('support_off', new OrderDraft($this->footA(), 'support', at: '1_0'));
        $this->assertSame(1, count($this->put(new OrderDraft($this->footA(), 'move', to: '1_0'))));
    }

    public function testRetreatPlacesAreOnlyForARulesetWhoseUnitsFallBack(): void
    {
        $this->refuses('too_many_choices', new OrderDraft($this->footA(), 'hold', retreat: ['1_0', '0_1', '1_0', '0_1']));
        $this->refuses('too_many_choices', new OrderDraft($this->footB(), 'move', to: '3_1', retreat: ['2_0', '3_1', '3_2', '2_0']));
        $ok = $this->put(new OrderDraft($this->footA(), 'hold', retreat: ['1_0', '0_1']));
        $this->assertSame(['1_0', '0_1'], $ok[0]['retreat']);

        $this->start(['resolution' => ['dislodged' => 'destroy']]);
        $this->seat();
        $this->refuses('bad_order', new OrderDraft($this->footA(), 'hold', retreat: ['1_0']));
        $this->assertSame(1, count($this->put(new OrderDraft($this->footA(), 'hold'))));

        $this->start(['resolution' => ['dislodged' => 'retreat', 'retreat' => ['max_choices' => 1]]]);
        $this->seat();
        $this->refuses('too_many_choices', new OrderDraft($this->footA(), 'hold', retreat: ['1_0', '0_1']));
    }

    public function testADestroyedUnitCannotBeOrdered(): void
    {
        $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $this->footA()]);
        $this->refuses('unit_gone', new OrderDraft($this->footA(), 'hold'));
        $this->assertSame('unit_gone', $this->refusal(fn() => $this->game->book->clear($this->round, $this->north['side'], [$this->footA()])));
    }

    public function testAnExtraOrderTypeIsLeftToTheRulesetsCheck(): void
    {
        $this->start(['orders' => ['support' => ['enabled' => true], 'extra' => ['raise']]]);
        $this->seat();
        // the config ruleset knows no extra type and refuses it as it would any shape it does not know
        $this->refuses('bad_order', new OrderDraft($this->footA(), 'raise', to: '1_0'));

        $ruleset = new class (\RealmForge\Core\Rulesets::load('orderstest') + []) extends \RealmForge\Orders\Rulesets\ConfigOrdersRuleset {
            public ?\RealmForge\Orders\BoardView $seen = null;

            public function orderTypes(): array
            {
                return ['types' => ['hold', 'move', 'support', 'raise'], 'support' => ['enabled' => true, 'foreign' => true], 'extra' => ['raise']];
            }

            public function checkOrder(OrderDraft $order, \RealmForge\Orders\BoardView $board): ?string
            {
                $this->seen = $board;
                return $order->to === '1_0' ? null : 'bad_place';
            }
        };
        $game = new \RealmForge\Orders\Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $this->db()->execute('DELETE FROM rounds');
        $round = $game->rounds->start('Round 2', 10);
        $user = $this->user('eve');
        $joined = $game->joiner->join($round, $user, 'north', null);
        $stored = $game->book->set($round, $joined['side_id'], [new OrderDraft($joined['units'][0], 'raise', to: '1_0', extra: ['what' => 'tower'])]);
        $this->assertSame(['unit' => $joined['units'][0], 'type' => 'raise', 'to' => '1_0', 'extra' => ['what' => 'tower']], array_diff_key($stored[0], ['revision' => 1, 'updated_at' => 1]));
        $this->assertSame('bad_place', $this->refusal(fn() => $game->book->set($round, $joined['side_id'], [new OrderDraft($joined['units'][0], 'raise', to: '0_1')])));
        // the check saw the writer's own units and the map, and nothing of anyone else's
        $this->assertSame(array_map('strval', $joined['units']), array_map('strval', array_keys($ruleset->seen?->own ?? [])));
        $this->assertSame(12, count($ruleset->seen?->terrain ?? []));
    }

    // ------------------------------------------------------------------ the side and the turn

    public function testNoSideAndASideThatIsOut(): void
    {
        $this->assertSame('no_side', $this->refusal(fn() => $this->game->book->set($this->round, 424242, [new OrderDraft($this->footA(), 'hold')])));
        $this->assertSame('no_side', $this->refusal(fn() => $this->game->book->clearAll($this->round, 424242)));
        $this->db()->execute("UPDATE ord_sides SET status = 'out' WHERE side_id = :s", ['s' => $this->north['side']]);
        $this->refuses('side_out', new OrderDraft($this->footA(), 'hold'));
        $this->assertSame('side_out', $this->refusal(fn() => $this->game->book->clearAll($this->round, $this->north['side'])));
    }

    public function testOrdersCloseAtTheDeadlineLessTheLock(): void
    {
        $this->clock->set(self::at(0, 19, 54) + 59);
        $this->assertSame(1, count($this->put(new OrderDraft($this->footA(), 'hold'))), 'a second before the lock: still open');
        $this->clock->set(self::at(0, 19, 55));
        $this->refuses('turn_closed', new OrderDraft($this->footA(), 'move', to: '1_0'));
        $this->assertSame('turn_closed', $this->refusal(fn() => $this->game->book->clearAll($this->round, $this->north['side'])));
        $this->assertSame('turn_closed', $this->refusal(fn() => $this->game->book->clear($this->round, $this->north['side'], [$this->footA()])));
        $this->clock->set(self::at(0, 20, 30));
        $this->refuses('turn_closed', new OrderDraft($this->footA(), 'move', to: '1_0'));
        $this->assertSame([['unit' => $this->footA(), 'type' => 'hold', 'revision' => 1, 'updated_at' => self::at(0, 19, 54) + 59]],
            $this->game->book->ofSide($this->round, 1, $this->north['side']), 'what was written stays as it was');
    }

    public function testATurnThatIsBeingSettledOrIsSettledTakesNoOrders(): void
    {
        $this->db()->execute("UPDATE ord_turns SET status = 'resolving' WHERE round_id = :r", ['r' => $this->round]);
        $this->refuses('turn_closed', new OrderDraft($this->footA(), 'hold'));
        $this->db()->execute("UPDATE ord_turns SET status = 'resolved' WHERE round_id = :r", ['r' => $this->round]);
        $this->refuses('turn_closed', new OrderDraft($this->footA(), 'hold'));
        $this->db()->execute('DELETE FROM ord_turns WHERE round_id = :r', ['r' => $this->round]);
        $this->refuses('turn_closed', new OrderDraft($this->footA(), 'hold'));
    }

    public function testAnOrderGoesToTheOpenTurnAndNeverCarriesOver(): void
    {
        $this->put(new OrderDraft($this->footA(), 'move', to: '1_0'));
        $this->settle();
        $this->assertSame(2, $this->game->turns->open($this->round)['turn_no']);
        $this->assertSame([], $this->game->book->ofSide($this->round, 2, $this->north['side']), 'no standing orders: the new turn starts with none');
        $this->clock->set($this->clock->now() + 60);
        $this->put(new OrderDraft($this->footA(), 'hold'));
        $this->assertSame([1, 2], array_map('intval', array_column($this->db()->fetchAll(
            'SELECT turn_no FROM ord_orders WHERE round_id = :r ORDER BY turn_no', ['r' => $this->round]), 'turn_no')), 'each turn has its own row');
        $this->assertSame('move', $this->game->book->ofSide($this->round, 1, $this->north['side'])[0]['type'], 'the settled turn keeps what was ordered');
    }

    // ------------------------------------------------------------------ one transaction under the turn's lock

    public function testSeveralOrdersAreAllOrNone(): void
    {
        $this->put(new OrderDraft($this->footA(), 'hold'), new OrderDraft($this->footB(), 'hold'));
        $before = $this->game->book->ofSide($this->round, 1, $this->north['side']);
        $key = $this->refusal(fn() => $this->put(
            new OrderDraft($this->footA(), 'move', to: '1_0'),
            new OrderDraft($this->tower(), 'hold'),
            new OrderDraft($this->footB(), 'move', to: '9_9'),
        ));
        $this->assertSame('bad_place', $key);
        $this->assertSame($before, $this->game->book->ofSide($this->round, 1, $this->north['side']), 'the good orders were not kept, the old ones stand');
        $this->assertSame(2, $this->rows());

        // units not named keep their orders when others are written
        $this->put(new OrderDraft($this->footA(), 'move', to: '0_1'));
        $now = $this->game->book->ofSide($this->round, 1, $this->north['side']);
        $this->assertSame(['move', 'hold'], array_column($now, 'type'));

        // two orders for one unit in a request are a mistake, not a pick of the last
        $this->assertSame('bad_order', $this->refusal(fn() => $this->put(new OrderDraft($this->footA(), 'hold'), new OrderDraft($this->footA(), 'move', to: '1_0'))));
        $this->assertSame($now, $this->game->book->ofSide($this->round, 1, $this->north['side']));
    }

    public function testClearTakesOrdersBackSoTheUnitsHold(): void
    {
        $this->put(new OrderDraft($this->footA(), 'hold'), new OrderDraft($this->footB(), 'hold'), new OrderDraft($this->tower(), 'hold'));
        $this->assertSame(1, $this->game->book->clear($this->round, $this->north['side'], [$this->footA()]));
        $this->assertSame(0, $this->game->book->clear($this->round, $this->north['side'], [$this->footA()]), 'nothing left to take back');
        $this->assertSame(2, $this->game->book->ordered($this->round, 1, $this->north['side']));
        $this->assertSame('not_your_unit', $this->refusal(fn() => $this->game->book->clear($this->round, $this->north['side'], [$this->footB(), $this->south['units'][0]])));
        $this->assertSame(2, $this->game->book->ordered($this->round, 1, $this->north['side']), 'a refused clear takes nothing back');
        $this->assertSame(2, $this->game->book->clearAll($this->round, $this->north['side']));
        $this->assertSame(0, $this->rows());
    }

    public function testASideCannotTouchAnotherSidesOrders(): void
    {
        $this->put(new OrderDraft($this->footA(), 'hold'));
        $theirs = $this->south['units'][0];
        $this->assertSame('not_your_unit', $this->refusal(fn() => $this->game->book->set($this->round, $this->north['side'], [new OrderDraft($theirs, 'hold')])));
        $this->game->book->set($this->round, $this->south['side'], [new OrderDraft($theirs, 'hold')]);
        $this->assertSame('not_your_unit', $this->refusal(fn() => $this->game->book->set($this->round, $this->south['side'], [new OrderDraft($this->footA(), 'move', to: '1_0')])));
        $this->assertSame(1, $this->game->book->clearAll($this->round, $this->south['side']));
        $this->assertSame(1, $this->rows($this->north['side']), 'the other side\'s clear left it alone');
    }

    public function testAWriteTakesTheRowALockedSettlementHolds(): void
    {
        $other = new Database(static::$config);
        $other->connection()->beginTransaction();
        $other->fetchOne('SELECT status FROM ord_turns WHERE round_id = :r AND turn_no = 1 FOR UPDATE', ['r' => $this->round]);   // as a settlement does
        $this->db()->execute('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->assertThrows(\PDOException::class, fn() => $this->put(new OrderDraft($this->footA(), 'hold')), 'the write waits for the settlement');
            $this->assertSame(0, $this->rows(), 'and saves nothing');
        } finally {
            $other->connection()->rollBack();
            $this->db()->execute('SET SESSION innodb_lock_wait_timeout = 50');
            $other->disconnect();
        }
        $this->assertSame(1, count($this->put(new OrderDraft($this->footA(), 'hold'))), 'once the settlement is out of the way it writes');
    }

    public function testASettlementWaitsForAWriterThatHoldsTheRow(): void
    {
        $other = new Database(static::$config);
        $other->connection()->beginTransaction();
        $other->fetchOne('SELECT status FROM ord_turns WHERE round_id = :r AND turn_no = 1 FOR UPDATE', ['r' => $this->round]);   // as a write does
        $this->clock->set(self::at(0, 20));
        $this->db()->execute('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->assertThrows(\PDOException::class, fn() => $this->game->turns->settle($this->round, 1));
            $this->assertSame('open', $this->turn(1)['status'], 'the settlement did not go ahead around the writer');
        } finally {
            $other->connection()->rollBack();
            $this->db()->execute('SET SESSION innodb_lock_wait_timeout = 50');
            $other->disconnect();
        }
        $this->assertTrue($this->game->turns->settle($this->round, 1));
    }

    // ------------------------------------------------------------------ what the modules hear

    public function testTheHookTellsThatOrdersChangedAndNeverWhatTheyAre(): void
    {
        $seen = [];
        $this->game->hooks->add('orders.set', static function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->put(new OrderDraft($this->footA(), 'move', to: '1_0', retreat: ['0_1']), new OrderDraft($this->footB(), 'hold'));
        $this->put(new OrderDraft($this->footB(), 'hold'));   // the same again: no change, no event
        $this->game->book->clear($this->round, $this->north['side'], [$this->footA()]);
        $this->assertSame([
            ['round_id' => $this->round, 'turn_no' => 1, 'side_id' => $this->north['side'], 'units' => [$this->footA(), $this->footB()], 'slots' => [], 'cleared' => false],
            ['round_id' => $this->round, 'turn_no' => 1, 'side_id' => $this->north['side'], 'units' => [$this->footA()], 'slots' => [], 'cleared' => true],
        ], $seen);
        $this->assertNotContains('1_0', json_encode($seen, JSON_THROW_ON_ERROR), 'no place of an order is in what a module hears');
    }

    public function testNoHookWhenAnOrderIsRefused(): void
    {
        $seen = 0;
        $this->game->hooks->add('orders.set', static function () use (&$seen): void {
            $seen++;
        });
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'move', to: '9_9'));
        $this->assertSame(0, $seen);
    }
}
