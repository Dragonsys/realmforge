<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\SideSeat;
use RealmForge\Orders\SideStart;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * Joining a round and being idle (docs/ORDERS_PLAN.md): a player takes a seat or a place and the ruleset's startSide() puts the
 * side's units on the map, in one transaction, with every refusal the plan names; and a side that writes no order for turn after
 * turn is marked dormant and then out, and wakes up with its next order.
 */
final class OrdersSidesTest extends OrdersGameCase
{
    // ------------------------------------------------------------------ joining

    public function testAPlayerTakesASeatAndTheSeatsUnitsStandOnTheMap(): void
    {
        $user = $this->user('ann');
        $joined = $this->game->joiner->join($this->round, $user, 'north', 'Northern Banner');
        $this->assertSame(['Northern Banner', 'north'], [$joined['name'], $joined['seat']]);
        $this->assertCount(4, $joined['units']);
        $side = $this->side($joined['side_id']);
        $this->assertSame([$user, 'north', 'Northern Banner', 'active', 0], [(int)$side['user_id'], $side['seat'], $side['name'], $side['status'], (int)$side['idle_turns']]);
        $this->assertSame((string)$this->clock->now(), (string)$side['joined_at']);

        $stands = [];
        foreach ($this->db()->fetchAll("SELECT o.place_key, u.type, u.created_turn, o.owner_kind, o.owner_ref FROM map_occupants o
            JOIN ord_units u ON u.unit_id = o.ref_id WHERE o.round_id = :r AND o.kind = 'unit' ORDER BY o.place_key", ['r' => $this->round]) as $r) {
            $stands[$r['place_key']] = "{$r['type']}/{$r['created_turn']}/{$r['owner_kind']}/{$r['owner_ref']}";
        }
        $side = $joined['side_id'];
        $this->assertSame(['0_0' => "footman/1/side/$side", '1_1' => "ship/1/side/$side", '2_0' => "tower/1/side/$side", '3_0' => "footman/1/side/$side"], $stands);

        $units = $this->game->units->forSide($this->round, $side);
        $this->assertSame(['footman', 'footman', 'tower', 'ship'], array_column($units, 'type'));
        $this->assertSame(['0_0', '3_0', '2_0', '1_1'], array_column($units, 'place'));
        $this->assertSame([['0_1', '1_0'], ['2_0', '3_1'], [], []], array_column($units, 'moves'), 'a footman moves to its plain and hill neighbours, a tower and a ship are locked in');
        $news = $this->game->news->feed($this->round);
        $this->assertSame('orders_joined', $news[0]['event']);
        $this->assertSame(['name' => 'Northern Banner'], $news[0]['params']);
        $this->assertContains('Northern Banner has joined the round.', (new \RealmForge\Core\Lang('orderstest'))->t('news.orders_joined', $news[0]['params']));
        $this->assertSame(1, $this->game->playerCount($this->round));
        $this->assertTrue($this->game->hasEmpire($user));
    }

    public function testTheSeatsNameIsTheDefaultSideName(): void
    {
        $joined = $this->game->joiner->join($this->round, $this->user('ann'), 'south', null);
        $this->assertSame('South', $joined['name']);
    }

    public function testTheRulesetsStartSideChoosesTheUnitsAndGetsWhatThePlayerChose(): void
    {
        $got = [];
        $ruleset = new class (Rulesets::load('orderstest'), $got) extends ConfigOrdersRuleset {
            /** @param array<int,mixed> $log */
            public function __construct(array $config, public array &$log)
            {
                parent::__construct($config);
            }

            public function startSide(SideSeat $seat, array $choices): SideStart
            {
                $this->log[] = [$seat->key, $seat->name, $seat->start, $choices];
                return new SideStart([['type' => 'footman', 'place' => $choices['at'] ?? '0_1']]);
            }
        };
        $game = new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $this->db()->execute('DELETE FROM rounds');
        $round = $game->rounds->start('Round 2', 10);
        $joined = $game->joiner->join($round, $this->user('ann'), 'north', 'Ann', ['at' => '3_2']);
        $this->assertSame([['north', 'Ann', ['0_0' => 'footman', '2_0' => 'tower'], ['at' => '3_2']]], $got);
        $this->assertSame('3_2', $game->units->forSide($round, $joined['side_id'])[0]['place']);
        $this->assertCount(1, $joined['units']);
    }

    public function testEveryRefusalOfJoining(): void
    {
        $ann = $this->user('ann');
        $this->game->joiner->join($this->round, $ann, 'north', 'Ann');
        $this->assertSame('already_joined', $this->refusal(fn() => $this->game->joiner->join($this->round, $ann, 'south', 'Anna')));
        $this->assertSame('seat_taken', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('bob'), 'north', 'Bob')));
        $this->assertSame('no_such_seat', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('bob'), 'west', 'Bob')));
        $this->assertSame('no_such_seat', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('bob'), null, 'Bob')), 'a game with seats needs one');
        $this->assertSame('side_name_taken', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('bob'), 'south', 'ann')), 'whatever the case');
        foreach (['ab', 'Bo  b', '-Bob', 'Bob<script>', str_repeat('x', 33)] as $bad) {
            $this->assertSame('bad_side_name', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('bob'), 'south', $bad)), "name '$bad'");
        }
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_sides WHERE round_id = :r', ['r' => $this->round]), 'a refusal leaves no side behind');
        $this->assertSame(4, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM map_occupants WHERE round_id = :r AND kind = 'unit'", ['r' => $this->round]), 'nor any unit');
    }

    public function testJoiningIsClosedWhenTheRoundIsOverOrHasNoOpenTurn(): void
    {
        $bob = $this->user('bob');
        $this->clock->set($this->clock->now() + 11 * 86400);   // the ten days are over
        $e = $this->assertThrows(GameError::class, fn() => $this->game->joiner->join($this->round, $bob, 'north', 'Bob'));
        $this->assertSame(['join_closed', ['why' => 'over']], [$e instanceof GameError ? $e->key : '', $e instanceof GameError ? $e->params : []]);
        $this->assertContains('can no longer join this round: the round is not taking new sides.', (new \RealmForge\Core\Lang('orderstest'))->t('error.join_closed', ['why' => 'over']));

        $this->clock->set(self::at(0, 9));
        $this->db()->execute("UPDATE ord_turns SET status = 'resolved' WHERE round_id = :r", ['r' => $this->round]);   // a closing round has no open turn
        $this->assertSame('join_closed', $this->refusal(fn() => $this->game->joiner->join($this->round, $bob, 'north', 'Bob')));
        $this->db()->execute("UPDATE ord_turns SET status = 'open' WHERE round_id = :r", ['r' => $this->round]);
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :r", ['r' => $this->round]);
        $this->assertSame('join_closed', $this->refusal(fn() => $this->game->joiner->join($this->round, $bob, 'north', 'Bob')));
        $this->assertSame('no_round', $this->refusal(fn() => $this->game->joiner->join(987654, $bob, 'north', 'Bob')));
    }

    public function testASideJoiningLateJoinsTheOpenTurn(): void
    {
        $this->settle();
        $joined = $this->game->joiner->join($this->round, $this->user('late'), 'south', 'Late');
        $this->assertSame([2], array_unique(array_map(static fn(array $r): int => (int)$r['created_turn'],
            $this->db()->fetchAll('SELECT created_turn FROM ord_units WHERE side_id = :s', ['s' => $joined['side_id']]))));
    }

    public function testASideWhoseUnitsCannotBePlacedIsNotLeftHalfMade(): void
    {
        $ruleset = new class (Rulesets::load('orderstest')) extends ConfigOrdersRuleset {
            public function startSide(SideSeat $seat, array $choices): SideStart
            {
                return new SideStart([['type' => 'footman', 'place' => '0_0'], ['type' => 'footman', 'place' => '0_0']]);   // the second finds it taken
            }
        };
        $game = new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $this->db()->execute('DELETE FROM rounds');
        $round = $game->rounds->start('Round 2', 10);
        $e = $this->assertThrows(GameError::class, fn() => $game->joiner->join($round, $this->user('ann'), 'north', 'Ann'));
        $this->assertSame('map_full', $e instanceof GameError ? $e->key : '');
        foreach (['ord_sides', 'ord_units'] as $table) {
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table"), "$table is empty again");
        }
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM map_occupants WHERE kind = 'unit'"));
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'orders_joined'"));
    }

    public function testASpawnedSideGetsItsPlacesFromTheMapAndTheLimitClosesTheRound(): void
    {
        $this->start(['sides' => ['mode' => 'spawn', 'spawn' => ['footman', 'footman'], 'max' => 2]]);
        $a = $this->game->joiner->join($this->round, $this->user('ann'), null, 'Ann');
        $b = $this->game->joiner->join($this->round, $this->user('bob'), null, 'Bob');
        $this->assertSame([null, null], [$this->side($a['side_id'])['seat'], $this->side($b['side_id'])['seat']]);
        $places = array_merge(array_column($this->game->units->forSide($this->round, $a['side_id']), 'place'),
            array_column($this->game->units->forSide($this->round, $b['side_id']), 'place'));
        $this->assertCount(4, array_unique($places), 'four units on four different places');
        $this->assertFalse(in_array('1_1', $places, true), 'none on the lake');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->joiner->join($this->round, $this->user('cat'), null, 'Cat'));
        $this->assertSame(['join_closed', ['why' => 'full']], [$e instanceof GameError ? $e->key : '', $e instanceof GameError ? $e->params : []]);
        $this->assertSame('no_such_seat', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('dan'), 'north', 'Dan')), 'there are no seats to ask for');
    }

    public function testTwoSidesCannotShareANameInARound(): void
    {
        $this->join('north', 'Same');
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute("INSERT INTO ord_sides (round_id, user_id, name, joined_at, state) VALUES (:r, :u, 'same', 0, '{}')",
            ['r' => $this->round, 'u' => $this->user('x')]), 'the key stands behind the check');
    }

    public function testTheJoinActionIsOnTheApi(): void
    {
        $actions = $this->game->apiActions();
        $this->assertSame(['join', 'set_order', 'set_orders', 'clear_order', 'clear_orders', 'set_side_order', 'clear_side_order', 'rename_unit'], array_keys($actions));
        $this->assertSame(['name', 'seat', 'choices'], $actions['join']['params']);
        $user = $this->user('ann');
        $out = ($actions['join']['run'])($user, ['name' => 'Ann', 'seat' => 'south']);
        $this->assertSame(['Ann', 'south'], [$out['name'], $out['seat']]);
        $this->assertSame('already_joined', $this->refusal(fn() => ($actions['join']['run'])($user, ['name' => 'Anna', 'seat' => 'north'])));
        $e = $this->assertThrows(GameError::class, fn() => ($actions['join']['run'])($this->user('bob'), ['name' => 'Bob', 'seat' => ['x']]));
        $this->assertSame(['bad_param', ['param' => 'seat']], [$e instanceof GameError ? $e->key : '', $e instanceof GameError ? $e->params : []]);
    }

    // ------------------------------------------------------------------ idle sides

    /** Idle counting with the numbers a test wants. */
    private function idleGame(?int $dormantAfter, ?int $outAfter): void
    {
        $this->start(['idle' => ['dormant_after' => $dormantAfter, 'out_after' => $outAfter]]);
    }

    private function orderFor(int $user, int $unit): void
    {
        $this->game->book->set($this->round, $this->game->sideOf($user)[1], [new OrderDraft($unit, 'hold')]);
    }

    /** @return array{0:string, 1:int} status and idle count of a side */
    private function state(int $side): array
    {
        $s = $this->side($side);
        return [$s['status'], (int)$s['idle_turns']];
    }

    public function testASilentSideIsCountedThenDormantThenOut(): void
    {
        $this->idleGame(2, 2);
        $ann = $this->join('north');
        $bob = $this->join('south');
        $seen = [];
        for ($turn = 1; $turn <= 5; $turn++) {
            if ($turn !== 5) {
                $this->clock->set($this->clock->now() + 60);
                $this->orderFor($bob['user'], $bob['units'][0]);   // bob writes every turn
            }
            $this->settle();
            $seen[] = [$this->state($ann['side']), $this->state($bob['side'])];
        }
        $this->assertSame([
            [['active', 1], ['active', 0]],
            [['dormant', 2], ['active', 0]],   // dormant_after reached
            [['dormant', 3], ['active', 0]],
            [['out', 4], ['active', 0]],       // out_after turns after that
            [['out', 4], ['active', 1]],       // an out side is not counted any more; bob was silent this once
        ], $seen);
        $this->assertSame(1, $this->game->playerCount($this->round), 'a side that is out is not in play');
        $this->assertSame(['South'], array_column($this->game->rankings($this->round, 10), 'name'));
    }

    public function testAnOrderWakesADormantSideAndEndsTheCount(): void
    {
        $this->idleGame(1, null);
        $ann = $this->join('north');
        $this->settle();
        $this->assertSame(['dormant', 1], $this->state($ann['side']));
        $this->clock->set($this->clock->now() + 60);
        $this->orderFor($ann['user'], $ann['units'][0]);
        $this->assertSame(['active', 0], $this->state($ann['side']), 'the first order makes it active again, at once');
        $this->settle();
        $this->assertSame(['active', 0], $this->state($ann['side']));
        $this->settle();
        $this->assertSame(['dormant', 1], $this->state($ann['side']), 'and a silent turn counts from one again');
    }

    public function testClearingAnOrderDoesNotWakeADormantSide(): void
    {
        $this->idleGame(1, null);
        $ann = $this->join('north');
        $this->orderFor($ann['user'], $ann['units'][0]);
        $this->game->book->clearAll($this->round, $ann['side']);
        $this->settle();
        $this->assertSame(['dormant', 1], $this->state($ann['side']), 'an order written and taken back is no order at the settlement');
    }

    public function testASideThatIsOutCanGiveNoMoreOrders(): void
    {
        $this->idleGame(1, 1);
        $ann = $this->join('north');
        $this->settle();
        $this->settle();
        $this->assertSame(['out', 2], $this->state($ann['side']));
        $this->assertSame('side_out', $this->refusal(fn() => $this->orderFor($ann['user'], $ann['units'][0])));
        $this->assertSame(['out', 2], $this->state($ann['side']), 'and nothing wakes it');
    }

    public function testNoDormantOrOutByDefault(): void
    {
        $this->idleGame(null, null);
        $ann = $this->join('north');
        for ($i = 0; $i < 4; $i++) {
            $this->settle();
        }
        $this->assertSame(['active', 4], $this->state($ann['side']), 'it simply holds for ever');
    }

    public function testASideThatJoinedDuringATurnIsNotCountedForIt(): void
    {
        $this->idleGame(1, null);
        $ann = $this->join('north');
        $this->settle();   // turn 1: ann was there from the start
        $this->clock->set($this->clock->now() + 3600);
        $late = $this->join('south');   // joins turn 2 an hour after it opened
        $this->settle();
        $this->assertSame(['active', 0], $this->state($late['side']), 'it was not there for all of turn 2');
        $this->assertSame(['dormant', 2], $this->state($ann['side']));
        $this->settle();
        $this->assertSame(['dormant', 1], $this->state($late['side']));
    }

    public function testOrdersWrittenForATurnAreKeptAfterItIsSettledAndNeverCarryOver(): void
    {
        $this->idleGame(1, null);
        $ann = $this->join('north');
        $this->orderFor($ann['user'], $ann['units'][0]);
        $this->settle();
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r AND turn_no = 1', ['r' => $this->round]));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r AND turn_no = 2', ['r' => $this->round]));
        $this->settle();
        $this->assertSame(['dormant', 1], $this->state($ann['side']), 'last turn\'s order did not stand in for this turn\'s');
    }
    /** The admin may make an Orders map again only until the first side joins, since its units stand on the places (#374). */
    public function testTheAdminMayMakeTheMapAgainOnlyBeforeTheFirstSideJoins(): void
    {
        $this->assertFalse($this->game->map()->locked($this->round), 'no side yet');
        $this->game->map()->regenerate($this->round);
        $this->join('north');
        $this->assertTrue($this->game->map()->locked($this->round), 'a side has joined');
        $this->assertSame('map_locked', $this->refusal(fn() => $this->game->map()->regenerate($this->round)));
    }
}
