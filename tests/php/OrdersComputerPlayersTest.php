<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ComputerSchedule;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\LlmTools;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Computer\LastCall;
use RealmForge\Orders\Computer\OrdersHost;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrderDraft;

require_once __DIR__ . '/OrdersGameCase.php';
require_once __DIR__ . '/ComputerLlmTest.php';

/**
 * Computer players in the Orders family (#333, docs/CORE_SPEC.md#computer-players, docs/RULESETS.md#computer-players-orders), on the
 * Reedmere ruleset against a real database: a computer joins a free seat through the same join a person uses and never takes a taken one,
 * it writes an order for every unit before the lock and so is not idle, it is shown only what its own side sees, it backs its own attack,
 * a whole round of computers runs through settlement, a computer never ends a round, the scheduler's call before the lock reaches every
 * computer, and the language-model driver has Orders actions to call.
 *
 * Reedmere's board (8 by 6): each house starts with a tower on its hill, a warband on the staithe beside it and a barge next to that:
 * alder (`1_1`, `2_1`, `3_1`), heron (`6_1`, `5_1`, `4_1`), otter (`1_4`, `2_4`, `3_4`) and sedge (`6_4`, `5_4`, `4_4`). The first turn is
 * due at 20:00 and orders lock at 19:50; the clock starts at 08:00.
 */
final class OrdersComputerPlayersTest extends OrdersGameCase
{
    protected const RULESET = 'reedmere';

    protected function start(array $changes = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute("DELETE FROM settings WHERE name LIKE 'computer%'");
        $config = array_replace(Rulesets::load('reedmere'), $changes);
        $this->game = new Game($this->db(), $this->ruleset($config), static::$config, $this->clock, new SeededRandom(5));
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    private function host(): OrdersHost
    {
        return new OrdersHost($this->game, new Lang('reedmere'), new SeededRandom(1));
    }

    /** @return list<array<string,mixed>> the side's orders for the open turn, lowest unit first */
    private function orders(int $side): array
    {
        $turn = (int)$this->game->turns->open($this->round)['turn_no'];
        return $this->game->book->ofSide($this->round, $turn, $side);
    }

    private function sideOf(int $user): int
    {
        return (int)$this->game->sides->forPlayer($this->round, $user)['side_id'];
    }

    /** @return list<int> */
    private function unitsOf(int $side): array
    {
        return $this->game->sides->unitIds($side);
    }

    private function placeOf(int $unit): ?string
    {
        $place = $this->db()->fetchValue("SELECT place_key FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u", ['r' => $this->round, 'u' => $unit]);
        return $place === null ? null : (string)$place;
    }

    /** A computer account of the admin's own making, with no side in the round (as one added before the round began). */
    private function bare(): int
    {
        $id = $this->game->players->registerComputer('Reedling' . random_int(10, 99));
        $rhythm = ComputerSchedule::roll(new SeededRandom(3));
        $this->db()->execute(
            "INSERT INTO computer_players (user_id, personality, difficulty, timezone, play_start, play_hours, sessions, manual, next_wake_at, created_at)
             VALUES (:u, 'builder', 'normal', :tz, :start, :hours, :sessions, 1, :next, 0)",
            ['u' => $id, 'tz' => $rhythm['timezone'], 'start' => $rhythm['play_start'], 'hours' => $rhythm['play_hours'], 'sessions' => $rhythm['sessions'],
                'next' => $this->clock->now() + 60]);
        return $id;
    }

    // ------------------------------------------------------------------ joining

    public function testItJoinsAFreeSeatThroughTheSameJoinAndNeverTakesOneAPersonHolds(): void
    {
        $ann = $this->join('alder');
        $ids = [$this->game->computers()->add('builder', 'normal', true), $this->game->computers()->add('raider', 'hard', true),
            $this->game->computers()->add('turtle', 'easy', true)];
        $seats = [];
        foreach ($ids as $id) {
            $side = $this->game->sides->forPlayer($this->round, $id);
            $this->assertTrue($side !== null, 'each computer has a side');
            $seats[] = $side['seat'];
            $this->assertSame(3, count($this->unitsOf($side['side_id'])), 'with the units its seat starts with');
        }
        sort($seats);
        $this->assertSame(['heron', 'otter', 'sedge'], $seats, 'the three seats the person left, one each');
        $this->assertSame('alder', $this->game->sides->forPlayer($this->round, $ann['user'])['seat'], 'the person keeps theirs');
        $this->assertSame(4, $this->game->sides->countAll($this->round));

        $before = (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1');
        $this->assertSame('join_closed', $this->refusal(fn() => $this->game->computers()->add('builder', 'normal', true)), 'a full round turns a fifth player away as it does a person');
        $this->assertSame($before, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1'), 'and leaves no account behind');
        $this->assertTrue($this->game->computers()->isComputer($ids[0]));
        $this->assertFalse($this->game->computers()->isComputer($ann['user']));
    }

    public function testAFullRoundReportsNoSideWhenAComputerWakes(): void
    {
        foreach (['alder', 'heron', 'otter', 'sedge'] as $seat) {
            $this->join($seat);
        }
        $id = $this->bare();
        $result = $this->game->computers()->wake($id, true);
        $this->assertSame('no_empire', $result['skipped'], 'reported as the empire games report a round that has no room');
        $this->assertSame(null, $this->game->sides->forPlayer($this->round, $id));
        $this->assertSame(4, $this->game->sides->countAll($this->round), 'and no side was made');
    }

    public function testAWakeJoinsAComputerThatHasNoSideYet(): void
    {
        $this->join('alder');
        $id = $this->bare();
        $result = $this->game->computers()->wake($id, true);
        $this->assertSame(null, $result['skipped']);
        $this->assertTrue($this->game->sides->forPlayer($this->round, $id) !== null, 'it joined on its first wake');
        $this->assertTrue($result['played'] > 0, 'and wrote its orders in the same session');
    }

    public function testLeavingStepsTheSideOutOfPlayAndKeepsTheSeatTaken(): void
    {
        $id = $this->game->computers()->add('builder', 'normal', true);
        $side = $this->sideOf($id);
        $seat = (string)$this->game->sides->forPlayer($this->round, $id)['seat'];
        $this->game->computers()->remove($id);
        $this->assertSame('out', $this->side($side)['status']);
        $this->assertSame(0, count($this->game->computers()->rows()), 'it is off the admin\'s list');
        $this->assertTrue(in_array($seat, $this->game->sides->seatsTaken($this->round), true), 'the seat stays taken, as when a side is put out for silence');
        $this->assertFalse($this->host()->computerInPlay($id));
        $this->assertTrue($this->host()->computerInRound($id), 'it still has a place in the round');
        $this->assertFalse($this->host()->computerLeave($id), 'leaving twice does nothing');
    }

    // ------------------------------------------------------------------ writing orders

    public function testItWritesAnOrderForEveryUnitBeforeTheLockAndIsNotIdle(): void
    {
        $ann = $this->join('alder');
        $ids = [$this->game->computers()->add('builder', 'normal', true), $this->game->computers()->add('raider', 'normal', true),
            $this->game->computers()->add('turtle', 'normal', true)];
        $this->assertTrue($this->clock->now() < $this->game->turns->open($this->round)['deadline'] - 600, 'before the lock');
        foreach ($ids as $id) {
            $result = $this->game->computers()->wake($id, true);
            $this->assertSame(null, $result['skipped']);
            $this->assertSame(null, $result['error']);
            $side = $this->sideOf($id);
            $orders = $this->orders($side);
            $this->assertSame($this->unitsOf($side), array_map(static fn(array $o): int => $o['unit'], $orders), 'one order for each of its units');
            foreach ($orders as $o) {
                $this->assertTrue(in_array($o['type'], ['hold', 'move', 'support'], true));
            }
        }
        $this->assertSame([], $this->orders($this->sideOf($ann['user'])), 'the person\'s side is untouched');
        $this->settle();
        foreach ($ids as $id) {
            $side = $this->side($this->sideOf($id));
            $this->assertSame(['active', 0], [$side['status'], (int)$side['idle_turns']], 'a computer that wrote orders is not idle');
        }
        $this->assertSame(1, (int)$this->side($this->sideOf($ann['user']))['idle_turns'], 'where the silent person is');
    }

    public function testASecondWakeOfTheSameTurnLeavesWrittenOrdersAlone(): void
    {
        $id = $this->game->computers()->add('builder', 'normal', true);
        $this->game->computers()->wake($id, true);
        $before = $this->orders($this->sideOf($id));
        $again = $this->game->computers()->wake($id, true);
        $this->assertSame(0, $again['played'], 'nothing is left to write');
        $this->assertSame($before, $this->orders($this->sideOf($id)), 'and the orders are as they were, revision and all');
    }

    public function testAnOrderForTheLockedTurnIsRefusedLikeAPersonsAndNotRetried(): void
    {
        $id = $this->game->computers()->add('builder', 'normal', true);
        $this->clock->set($this->game->turns->open($this->round)['deadline'] - 300);   // five minutes before the deadline: locked since ten
        $result = $this->game->computers()->wake($id, true);
        $this->assertSame(0, $result['played'], 'it is shown a locked turn and writes nothing');
        $this->assertSame(0, $result['refused']);
        $e = $this->assertThrows(GameError::class, fn() => $this->host()->computerPlay($id, 'set_order', ['unit' => $this->unitsOf($this->sideOf($id))[0], 'type' => 'hold']));
        $this->assertSame('turn_closed', $e instanceof GameError ? $e->key : '', 'the game itself refuses it');
    }

    /** Start the round again with the scripted strategy (tests/php/OrdersScriptedStrategy.php) playing every computer. */
    private function scripted(bool $stubborn): void
    {
        require_once __DIR__ . '/OrdersScriptedStrategy.php';
        \RealmForge\Rulesets\Reedmere\ScriptedStrategy::$calls = 0;
        \RealmForge\Rulesets\Reedmere\ScriptedStrategy::$stubborn = $stubborn;
        $config = Rulesets::load('reedmere');
        $this->start(['computer' => ['strategy' => 'ScriptedStrategy'] + $config['computer']]);
    }

    public function testASideWhoseFirstOrderIsRefusedIsAskedAgainAndCanFallBack(): void
    {
        $this->scripted(false);
        $id = $this->game->computers()->add('builder', 'normal', true);
        $unit = $this->unitsOf($this->sideOf($id))[0];
        $result = $this->game->computers()->wake($id, true);
        $this->assertSame([1, 1, null], [$result['played'], $result['refused'], $result['error']], 'the refusal and then the fall-back');
        $orders = $this->orders($this->sideOf($id));
        $this->assertSame([[$unit, 'hold']], array_map(static fn(array $o): array => [$o['unit'], $o['type']], $orders), 'the unit holds instead');
        $this->assertSame(3, \RealmForge\Rulesets\Reedmere\ScriptedStrategy::$calls, 'a pass that plays nothing but is refused something gets another, and one more finds nothing left to do');
    }

    public function testAPassThatAddsNoNewRefusalAndPlaysNothingEndsTheSession(): void
    {
        $this->scripted(true);
        $id = $this->game->computers()->add('builder', 'normal', true);
        $result = $this->game->computers()->wake($id, true);
        $this->assertSame([0, 1], [$result['played'], $result['refused']], 'the same refused move is not tried a second time');
        $this->assertSame(2, \RealmForge\Rulesets\Reedmere\ScriptedStrategy::$calls, 'and the second pass, which learns nothing new, is the last');
        $this->assertSame([], $this->orders($this->sideOf($id)));
    }

    // ------------------------------------------------------------------ what it sees

    public function testItIsShownOnlyWhatItsOwnSideSees(): void
    {
        $alder = $this->join('alder');
        $heron = $this->join('heron');
        $otter = $this->join('otter');
        $id = $this->game->computers()->add('builder', 'normal', true);   // takes the last seat, sedge
        $this->assertSame('sedge', $this->game->sides->forPlayer($this->round, $id)['seat']);
        $view = $this->host()->computerView($id);
        $json = (string)json_encode($view);

        $mine = $this->unitsOf($this->sideOf($id));
        $this->assertSame($mine, array_map(static fn(array $u): int => $u['unit_id'], $view['side']['units']));
        foreach ([$alder, $heron] as $far) {
            $this->assertFalse(str_contains($json, '"side":' . $far['side'] . ','), 'a house three steps or more away is not on its map');
        }
        $foreign = [];
        foreach ($view['map']['places'] as $key => $place) {
            foreach ($place['units'] as $u) {
                if (!$u['mine']) {
                    $foreign[] = $key;
                    $this->assertTrue($place['visible'], "$key: a rival unit is shown only on a place in sight");
                    $this->assertSame($otter['side'], $u['side'], 'only the house next door can be seen');
                }
            }
        }
        $this->assertTrue($foreign !== [], 'the house next door is in sight');
        $sight = $this->game->map->view($this->round, $this->game->mapSubject($id));
        $visible = array_column(array_filter($sight['places'], static fn(array $p): bool => $p['visible']), 'key');
        $this->assertSame([], array_diff($foreign, $visible), 'every rival unit it knows of is on a place the map page would show it on');
        $this->assertSame(array_column($sight['places'], 'key'), array_keys($view['map']['places']), 'and the places are those of its own map');

        // other sides' sealed orders are nowhere in what it reads: writing them changes nothing it is shown
        foreach ([$alder, $heron, $otter] as $other) {
            $units = $this->unitsOf($other['side']);
            $this->game->book->set($this->round, $other['side'], [new OrderDraft($units[0], 'hold'), new OrderDraft($units[2], 'hold')]);
        }
        $this->assertSame($json, (string)json_encode($this->host()->computerView($id)), 'what it is shown does not depend on any other side\'s orders');
        $this->assertSame([], $view['side']['orders'], 'it has written none of its own yet');
        foreach (['rankings', 'last_report'] as $key) {
            $this->assertTrue(array_key_exists($key, $view));
        }
        $this->assertSame(['rank', 'side_id', 'name', 'score', 'units'], array_keys($view['rankings'][0]), 'the rankings are the public ones');
    }

    // ------------------------------------------------------------------ playing

    /** The board of the attack: sedge's warband beside an otter warband that stands alone, with a second sedge warband to back it. */
    private function aBoardToAttackOn(): array
    {
        $this->join('alder');
        $this->join('heron');
        $otter = $this->join('otter');
        $id = $this->game->computers()->add('raider', 'normal', true);   // sedge
        $side = $this->sideOf($id);
        [$tower, $warband, $barge] = $this->unitsOf($side);
        $second = $this->db()->transaction(fn(): int => $this->game->units->create($this->round, $side, 'warband', '6_3', 1));
        $foe = $this->db()->transaction(fn(): int => $this->game->units->create($this->round, $otter['side'], 'warband', '5_3', 1));
        return ['user' => $id, 'side' => $side, 'tower' => $tower, 'warband' => $warband, 'barge' => $barge, 'second' => $second, 'foe' => $foe, 'otter' => $otter];
    }

    public function testItSendsAWarbandIntoALoneRivalAndBacksItWithTheOther(): void
    {
        $b = $this->aBoardToAttackOn();
        $this->assertSame(['6_4', '5_4', '4_4'], array_map($this->placeOf(...), [$b['tower'], $b['warband'], $b['barge']]));
        $result = $this->game->computers()->wake($b['user'], true);
        $this->assertSame(0, $result['refused'], 'every order it wrote was one the game takes: ' . implode('; ', $result['notes']));
        $orders = [];
        foreach ($this->orders($b['side']) as $o) {
            $orders[$o['unit']] = $o;
        }
        $this->assertSame(4, count($orders), 'an order for each of its four units');
        $this->assertSame(['move', '5_3'], [$orders[$b['warband']]['type'], $orders[$b['warband']]['to']], 'the warband beside the rival goes in');
        $this->assertSame(['support', '5_3', '5_4'], [$orders[$b['second']]['type'], $orders[$b['second']]['to'], $orders[$b['second']]['from']],
            'and the other warband backs the attack');
        $this->assertSame('hold', $orders[$b['tower']]['type']);

        // retreat lists are written with each order, only to places next to the unit
        $listed = 0;
        foreach ($orders as $id => $o) {
            $list = $o['retreat'] ?? [];
            $listed += count($list) > 0 ? 1 : 0;
            $this->assertTrue(count($list) <= 3 && count($list) === count(array_unique($list)), 'a short list with no repeats');
            $this->assertFalse(in_array($this->placeOf($id), $list, true), 'never the place it stands on');
            $this->assertFalse(in_array('5_3', $list), 'and never the place it is going to');
        }
        $this->assertTrue($listed > 0, 'at least one unit lists a place to fall back to');

        $this->settle();
        $this->assertSame('5_3', $this->placeOf($b['warband']), 'backed, it pushes the lone rival out and takes the place');
    }

    public function testAWholeRoundOfComputersRunsSeveralTurnsThroughSettlement(): void
    {
        $ids = [];
        foreach (['builder', 'raider', 'trader', 'turtle'] as $i => $personality) {
            $ids[] = $this->game->computers()->add($personality, ['easy', 'normal', 'hard', 'normal'][$i], true);
        }
        $this->assertSame(4, $this->game->sides->countAll($this->round));
        $played = 0;
        for ($turn = 1; $turn <= 6; $turn++) {
            foreach ($ids as $id) {
                $result = $this->game->computers()->wake($id, true);
                $this->assertSame(null, $result['error'], "turn $turn: no error");
                $played += $result['played'];
                $side = $this->sideOf($id);
                $this->assertSame(count($this->unitsOf($side)), count($this->orders($side)), "turn $turn: an order for every unit still in play");
            }
            $this->settle();
            $this->assertTrue($this->game->rounds->current() !== null, "turn $turn: the round goes on");
            $this->assertSame(null, $this->game->rounds->endReason($this->round), 'no computer ended it');
        }
        $this->assertTrue($played > 12, 'they played');
        foreach ($ids as $id) {
            $this->assertTrue($this->side($this->sideOf($id))['status'] !== 'out', 'none of them was put out for silence');
        }
        $this->assertSame(7, (int)$this->game->turns->open($this->round)['turn_no'], 'six turns were settled');
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM computer_activity WHERE refused > 0"), 'and the game refused none of what they asked');
    }

    // ------------------------------------------------------------------ a computer never ends a round

    public function testAMoveThatWouldCloseTheRoundIsTakenBackWhole(): void
    {
        $id = $this->game->computers()->add('builder', 'normal', true);
        $unit = $this->unitsOf($this->sideOf($id))[0];
        $round = $this->round;
        $this->game->hooks->add('orders.set', fn(array $event) => $this->game->rounds->close($round, null, 'testend'), 10, 'test');
        $e = $this->assertThrows(GameError::class, fn() => $this->host()->computerPlay($id, 'set_order', ['unit' => $unit, 'type' => 'hold']));
        $this->assertSame('computer_ends_round', $e instanceof GameError ? $e->key : '');
        $this->assertSame(null, $this->game->rounds->endReason($round), 'the close was rolled back with the move');
        $this->assertFalse($this->game->rounds->closed($round));
        $this->assertSame([], $this->orders($this->sideOf($id)), 'and so was the order');
    }

    public function testAnOrderThatEndsNothingIsPlayedAsItIs(): void
    {
        $id = $this->game->computers()->add('builder', 'normal', true);
        $unit = $this->unitsOf($this->sideOf($id))[0];
        $played = $this->host()->computerPlay($id, 'set_order', ['unit' => $unit, 'type' => 'hold']);
        $this->assertSame('hold', $played['order']['type']);
        $this->assertSame(1, count($this->orders($this->sideOf($id))));
    }

    // ------------------------------------------------------------------ timing

    public function testTheCallBeforeTheLockReachesEveryComputerOnceInsideTheWindow(): void
    {
        $ids = [$this->game->computers()->add('builder', 'normal', true), $this->game->computers()->add('raider', 'normal', true)];
        $this->db()->execute('UPDATE computer_players SET next_wake_at = :far', ['far' => $this->clock->now() + 40 * 86400]);
        $call = new LastCall($this->game, $this->game->computers(), $this->clock);
        $deadline = (int)$this->game->turns->open($this->round)['deadline'];
        $this->assertSame(7200, $call->window(), 'a daily turn is called in the last two hours');

        $this->assertSame('not yet', $call->run(), 'at 08:00 it is early');
        $this->assertSame([], $this->orders($this->sideOf($ids[0])));

        $this->clock->set($deadline - 600 - 3600);   // an hour before the lock
        $this->assertContains('called 2 computer player(s) for turn 1', $call->run());
        foreach ($ids as $id) {
            $side = $this->sideOf($id);
            $this->assertSame(count($this->unitsOf($side)), count($this->orders($side)), 'each has an order for every unit');
        }
        $wakes = (int)$this->db()->fetchValue('SELECT SUM(wakes) FROM computer_players');
        $this->assertContains('called 0 computer player(s)', $call->run(), 'a second call finds nothing left to do');
        $this->assertSame($wakes, (int)$this->db()->fetchValue('SELECT SUM(wakes) FROM computer_players'));
    }

    public function testTheCallIgnoresTheComputersOwnHoursAndLeavesThoseThatWroteAlone(): void
    {
        $one = $this->game->computers()->add('builder', 'normal', true);
        $two = $this->game->computers()->add('turtle', 'normal', true);
        $this->db()->execute('UPDATE computer_players SET play_start = 3, play_hours = 4, timezone = :tz, next_wake_at = :far',
            ['tz' => 'UTC', 'far' => $this->clock->now() + 40 * 86400]);   // awake 03:00 to 07:00 only
        $deadline = (int)$this->game->turns->open($this->round)['deadline'];
        $this->clock->set($deadline - 600 - 1800);
        $this->game->computers()->wake($two, true);   // one of them has written already
        $wrote = $this->orders($this->sideOf($two));
        $call = new LastCall($this->game, $this->game->computers(), $this->clock);
        $this->assertContains('called 1 computer player(s)', $call->run(), 'only the one with orders left, though it is asleep by its own hours');
        $this->assertSame(count($this->unitsOf($this->sideOf($one))), count($this->orders($this->sideOf($one))));
        $this->assertSame($wrote, $this->orders($this->sideOf($two)));
    }

    public function testNothingIsCalledOnceTheOrdersAreLockedOrWhenNoTurnIsOpen(): void
    {
        $this->game->computers()->add('builder', 'normal', true);
        $call = new LastCall($this->game, $this->game->computers(), $this->clock);
        $this->clock->set((int)$this->game->turns->open($this->round)['deadline'] - 300);
        $this->assertSame('no open turn', $call->run(), 'after the lock there is no use calling');
    }

    public function testTheComputerTasksAreRegisteredWithTheScheduler(): void
    {
        $scheduler = new \RealmForge\Core\Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertSame(['turns', 'computer_orders', 'computer_players'], $scheduler->taskNames());
        $id = $this->game->computers()->add('builder', 'normal', true);
        $this->clock->set((int)$this->game->turns->open($this->round)['deadline'] - 600 - 1800);
        $done = $scheduler->forceRun('computer_orders');
        $this->assertSame('success', $done['status'] ?? null);
        $side = $this->sideOf($id);
        $this->assertSame(count($this->unitsOf($side)), count($this->orders($side)));
    }

    // ------------------------------------------------------------------ the admin's list and the personalities

    public function testTheAdminsListShowsTheSidesAndTheTargetFillsTheSeats(): void
    {
        $this->join('alder');
        $this->game->computers()->settings()->setTarget(2);
        $made = $this->game->computers()->topUp();
        $this->assertSame(2, $made['founded'], 'the target is filled from the free seats');
        $rows = $this->game->computers()->rows();
        $this->assertSame(2, count($rows));
        foreach ($rows as $r) {
            $this->assertTrue($r['place'] !== null && $r['place']['status'] === 'active', 'each row shows its side');
            $this->assertTrue(in_array($r['place']['name'], ['House Heronsholm', 'House Otterbeck', 'House Sedgewater'], true), 'by the seat\'s name');
        }
        $this->assertSame(['builder' => 1.0, 'raider' => 1.0, 'trader' => 1.0, 'turtle' => 1.0], $this->host()->computerPersonalities());
        $this->game->computers()->settings()->setTarget(0);
        $this->game->computers()->topUp();
        $this->assertSame(0, count($this->game->computers()->rows()), 'lowering the target takes them out again');
    }

    // ------------------------------------------------------------------ the language-model driver

    public function testTheModelHasOrderCallsAndIsShownTheSidesOwnBoard(): void
    {
        $this->join('alder');
        $this->join('heron');
        $this->join('otter');
        $id = $this->game->computers()->add('raider', 'normal', true);
        $side = $this->sideOf($id);
        $units = $this->unitsOf($side);

        $host = $this->host();
        $tools = new LlmTools($host->computerActions(), $host->computerLlmActions());
        $this->assertSame(['set_order', 'clear_order', 'set_side_order', 'clear_side_order'], $tools->names());
        $defs = $tools->definitions();
        $order = array_values(array_filter($defs, static fn(array $d): bool => $d['function']['name'] === 'set_order'))[0];
        $this->assertSame('array', $order['function']['parameters']['properties']->retreat['type'], 'a fall-back list is a list');
        $this->assertSame('Reedmere', $host->computerGameName());

        $llm = new FakeLlmTransport();
        $this->game->computers()->llm()->useTransport($llm);
        $settings = $this->game->computers()->llm()->settings();
        $settings->save(['enabled' => '1', 'base_url' => 'https://llm.example.test/api/v1', 'model' => 'provider/model-name', 'chat' => '0', 'steps' => '4',
            'wake_cost' => '0.25', 'player_day' => '1', 'global_day' => '10', 'price_in' => '3', 'price_out' => '15']);
        $settings->setKey('sk-test-0123456789abcd');
        $settings->beat();
        $this->game->computers()->setLlm($id, true, '');
        $this->db()->execute('UPDATE computer_players SET timezone = :tz, play_start = 0, play_hours = 23, next_wake_at = :t WHERE user_id = :id',
            ['tz' => 'UTC', 't' => $this->clock->now() - 10, 'id' => $id]);
        $llm->queue[] = FakeLlmTransport::tools([['set_order', ['unit' => $units[1], 'type' => 'hold', 'retreat' => ['5_3']]],
            ['set_order', ['unit' => (string)$units[0], 'type' => 'hold']], ['end_session', '{}']]);
        $result = $this->game->computers()->runWorker();
        $this->assertContains('played 1 player(s) with the model for 2 move(s)', $result);

        $orders = [];
        foreach ($this->orders($side) as $o) {
            $orders[$o['unit']] = $o;
        }
        $this->assertSame('hold', $orders[$units[1]]['type'], 'a call of the model is an order of the game');
        $this->assertSame(['5_3'], $orders[$units[1]]['retreat'], 'with its list of places');
        $this->assertSame('hold', $orders[$units[0]]['type'], 'a unit named by its number in text too');

        $system = $llm->requests[0]['body']['messages'][0]['content'];
        $this->assertContains('sealed orders', $system, 'the Orders wording of the rules');
        $this->assertContains('Personality: raider', $system);
        $this->assertContains('Reedmere', $system);
        $this->assertContains('push', $system, 'and its own line for the personality');
        $state = $llm->requests[0]['body']['messages'][1]['content'];
        $this->assertContains('Your side as the game shows it', $state);
        $this->assertNotContains('turns now', $state, 'there are no turns to spend');
        $this->assertContains('"unit_id":' . $units[0], $state);
        $this->assertNotContains('"adjacent"', $state, 'the board is shown without the whole adjacency list');
    }
}
