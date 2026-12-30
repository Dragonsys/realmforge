<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Scheduler;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrdersFamily;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;

require_once __DIR__ . '/CombatTest.php';

/**
 * The Orders family against a real database, with the clock fixed: its tables, a round that starts with its first turn open,
 * and the task that settles a turn at the fixed hour in phase 1, when everything holds. A turn is settled once even with two
 * runners, a server that was down settles one turn and not a burst, a round that is closing opens no next turn, and the round's end
 * clears the family's tables.
 */
final class OrdersTurnsTest extends DbTestCase
{
    protected const RULESET = 'orderstest';

    /** A midnight UTC. */
    private const DAY = 1_798_156_800;

    private Clock $clock;
    private Game $game;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::DAY + 8 * 3600);   // 08:00
        $this->game = $this->game();
    }

    private function game(?Clock $clock = null): Game
    {
        $ruleset = OrdersFamily::ruleset(\RealmForge\Core\Rulesets::load('orderstest'));
        return new Game($this->db(), $ruleset, static::$config, $clock ?? $this->clock, new FixedRandom());
    }

    /** A round of 10 days, started at 08:00, whose first turn is due at 20:00 the same day. */
    private function round(): int
    {
        return $this->game->rounds->start('Round 1', 10);
    }

    private static function at(int $day, int $hour, int $minute = 0): int
    {
        return self::DAY + $day * 86400 + $hour * 3600 + $minute * 60;
    }

    /** @return array<string,mixed> */
    private function turn(int $round, int $no): array
    {
        return $this->db()->fetchOne('SELECT * FROM ord_turns WHERE round_id = :r AND turn_no = :n', ['r' => $round, 'n' => $no]) ?? [];
    }

    // ------------------------------------------------------------------ the tables

    public function testTheMigrationMakesTheFamilysTables(): void
    {
        $tables = array_column($this->db()->fetchAll("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'ord\\_%'"), 't');
        sort($tables);
        $this->assertSame(['ord_control', 'ord_events', 'ord_orders', 'ord_reports', 'ord_results', 'ord_side_orders', 'ord_sides', 'ord_turns', 'ord_units'], $tables);
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'orders/0001_orders'"), 'recorded under the family folder');
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'orders/0002_side_names'"), 'and the second one, that keeps side names apart');
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'orders/0003_side_orders'"), 'and the third, for the orders a side gives as a whole');
        $again = (new \RealmForge\Services\Migrator($this->db(), static::RULESET))->migrate();
        $this->assertTrue($again['success'], 'migrating again changes nothing');
    }

    public function testTheTurnsAreOnePerRoundAndNumberAndCascadeWithTheRound(): void
    {
        $round = $this->round();
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute(
            "INSERT INTO ord_turns (round_id, turn_no, status, opens_at, deadline) VALUES (:r, 1, 'open', 0, 0)", ['r' => $round]));
        $this->db()->execute('DELETE FROM rounds WHERE round_id = :r', ['r' => $round]);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns'), 'a deleted round leaves no turn');
    }

    // ------------------------------------------------------------------ a round starts

    public function testARoundOpensItsFirstTurnAndItsMap(): void
    {
        $round = $this->round();
        $turn = $this->turn($round, 1);
        $this->assertSame('open', $turn['status']);
        $this->assertSame((string)$this->clock->now(), (string)$turn['opens_at']);
        $this->assertSame((string)self::at(0, 20), (string)$turn['deadline'], 'twelve hours after 08:00 is the fixed hour 20:00');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns'));
        $this->assertTrue($this->game->map->exists($round), 'the map is made with the round');
        $this->assertSame(12, count($this->game->map->view($round, null, true)['places']), 'a fixed layout of 4 by 3, and nothing stands on it yet');
        $open = $this->game->turns->open($round);
        $this->assertSame([1, self::at(0, 20), 12 * 3600, true], [$open['turn_no'], $open['deadline'], $open['seconds_left'], $open['orders_open']]);
    }

    public function testTheLockClosesOrdersBeforeTheDeadline(): void
    {
        $round = $this->round();
        $this->clock->set(self::at(0, 19, 54));
        $this->assertTrue($this->game->turns->open($round)['orders_open'], 'six minutes before: open');
        $this->clock->set(self::at(0, 19, 55));
        $this->assertFalse($this->game->turns->open($round)['orders_open'], 'five minutes before: the lock has closed them');
        $this->assertSame(300, $this->game->turns->open($round)['seconds_left']);
    }

    public function testRoundsTheRulesetDoesNotRunAreLeftAlone(): void
    {
        $this->round();
        $this->db()->execute("UPDATE rounds SET ruleset = 'other'");
        $this->clock->set(self::at(0, 21));
        $this->assertSame([], $this->game->turns->due(), 'only this ruleset\'s rounds are settled');
    }

    // ------------------------------------------------------------------ settling

    public function testATurnThatIsNotDueIsNotSettled(): void
    {
        $round = $this->round();
        $this->clock->set(self::at(0, 19, 59));
        $this->assertSame([], $this->game->turns->due());
        $this->assertFalse($this->game->turns->settle($round, 1));
        $this->assertSame('open', $this->turn($round, 1)['status']);
        $this->assertSame(0, $this->game->turns->run());
    }

    public function testEverythingHoldsWhenATurnIsSettled(): void
    {
        $round = $this->round();
        $this->clock->set(self::at(0, 20, 2));
        $this->assertSame([['round_id' => $round, 'turn_no' => 1]], $this->game->turns->due());
        $this->assertSame(1, $this->game->turns->run());
        $one = $this->turn($round, 1);
        $this->assertSame('resolved', $one['status']);
        $this->assertSame((string)self::at(0, 20, 2), (string)$one['resolved_at']);
        $two = $this->turn($round, 2);
        $this->assertSame('open', $two['status'], 'the next turn is open');
        $this->assertSame((string)self::at(0, 20, 2), (string)$two['opens_at']);
        $this->assertSame((string)self::at(1, 20), (string)$two['deadline'], 'and is due at the fixed hour a turn later');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns WHERE round_id = :r', ['r' => $round]));
        $this->assertSame(2, $this->game->turns->open($round)['turn_no']);
        $this->assertSame([], $this->game->turns->due());
        $this->assertSame(0, $this->game->turns->run(), 'nothing is due now');
    }

    public function testASettledTurnIsPostedAsPublicNews(): void
    {
        $round = $this->round();
        $this->clock->set(self::at(0, 20));
        $this->game->turns->run();
        $feed = $this->game->news->feed($round);
        $this->assertCount(1, $feed);
        $this->assertSame('orders_turn_settled', $feed[0]['event']);
        $this->assertSame(['turn' => 1, 'next' => 2], $feed[0]['params']);
        $this->assertContains('Turn 1 has been settled. Turn 2 is open.', (new \RealmForge\Core\Lang('orderstest'))->t('news.orders_turn_settled', $feed[0]['params']));
    }

    public function testSettlingTellsTheModules(): void
    {
        $round = $this->round();
        $seen = [];
        $this->game->hooks->add('orders.resolved', static function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->game->hooks->add('round.daily', static function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => 'ann', 'e' => 'ann@example.test', 'p' => 'x']);
        $user = (int)$this->db()->lastInsertId();
        $this->db()->execute("INSERT INTO ord_sides (round_id, user_id, seat, name, joined_at, state) VALUES (:r, :u, 'north', 'Northern', 0, '{}')", ['r' => $round, 'u' => $user]);
        $side = (int)$this->db()->lastInsertId();
        $this->clock->set(self::at(0, 20));
        $this->game->turns->run();
        $this->assertSame([['round_id' => $round, 'turn_no' => 1], ['round_id' => $round, 'day' => 1, 'empires' => [$side]]], $seen,
            'orders.resolved, then round.daily for a game with turns a day long, naming the sides in play');
    }

    public function testNoDailyHookForShortTurns(): void
    {
        $config = \RealmForge\Core\Rulesets::load('orderstest');
        $config['turns'] = ['hour' => 20, 'length_hours' => 12, 'first_window_hours' => 2];
        $game = new Game($this->db(), new ConfigOrdersRuleset($config), static::$config, $this->clock, new FixedRandom());
        $round = $game->rounds->start('Round 1', 10);
        $seen = [];
        $game->hooks->add('round.daily', static function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->clock->set(self::at(0, 20));
        $this->assertSame(1, $game->turns->run());
        $this->assertSame([], $seen, 'a turn of twelve hours is not a day');
        $this->assertSame((string)self::at(1, 8), (string)$this->turn($round, 2)['deadline'], 'the next turn falls twelve hours on');
    }

    // ------------------------------------------------------------------ one settlement, once

    public function testTwoRunnersSettleATurnOnce(): void
    {
        $round = $this->round();
        $other = $this->game();
        $this->clock->set(self::at(0, 20, 1));
        // both read the same due list before either settles
        $mine = $this->game->turns->due();
        $theirs = $other->turns->due();
        $this->assertSame($mine, $theirs);
        $this->assertTrue($this->game->turns->settle($round, 1));
        $this->assertFalse($other->turns->settle($round, 1), 'the second finds it settled and does nothing');
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'orders_turn_settled'"), 'one piece of news');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns WHERE round_id = :r', ['r' => $round]), 'and one next turn');
        $this->assertSame(0, $other->turns->run());
    }

    public function testTheSchedulerTaskSettlesDueTurns(): void
    {
        $round = $this->round();
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertSame(['turns', 'computer_orders', 'computer_players'], $scheduler->taskNames());
        $this->clock->set(self::at(0, 20, 1));
        $done = $scheduler->forceRun('turns');
        $this->assertSame(['success', 'settled 1 turn(s)'], [$done['status'] ?? null, $done['result'] ?? null]);
        $this->assertSame('resolved', $this->turn($round, 1)['status']);
        $this->assertSame('settled 0 turn(s)', $scheduler->forceRun('turns')['result'] ?? null);
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns WHERE round_id = :r', ['r' => $round]), 'running again changes nothing');
    }

    // ------------------------------------------------------------------ no burst

    public function testAServerThatWasDownSettlesOneTurnAndNoBurst(): void
    {
        $round = $this->round();
        $this->clock->set(self::at(3, 9));   // off since the first deadline, two and a half days ago
        $this->assertSame(1, $this->game->turns->run());
        $this->assertSame('resolved', $this->turn($round, 1)['status']);
        $next = $this->turn($round, 2);
        $this->assertSame('open', $next['status']);
        $this->assertSame((string)self::at(3, 20), (string)$next['deadline'], 'the next deadline is the first fixed hour from now');
        $this->assertSame(0, $this->game->turns->run(), 'and the missed days are not owed');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns WHERE round_id = :r', ['r' => $round]));
        $this->clock->set(self::at(3, 20));
        $this->assertSame(1, $this->game->turns->run());
        $this->assertSame((string)self::at(4, 20), (string)$this->turn($round, 3)['deadline']);
    }

    public function testAdminMovedDeadlineReturnsToTheFixedHourAfterwards(): void
    {
        $round = $this->round();
        $this->db()->execute('UPDATE ord_turns SET deadline = :d WHERE round_id = :r', ['d' => self::at(0, 14, 30), 'r' => $round]);
        $this->clock->set(self::at(0, 14, 31));
        $this->assertSame(1, $this->game->turns->run());
        $this->assertSame((string)self::at(0, 20), (string)$this->turn($round, 2)['deadline']);
    }

    // ------------------------------------------------------------------ the end of a round

    public function testARoundThatIsClosingOpensNoNextTurn(): void
    {
        $round = $this->round();
        $this->db()->execute('UPDATE rounds SET ends_at = :e WHERE round_id = :r', ['e' => self::at(0, 20), 'r' => $round]);
        $this->clock->set(self::at(0, 20));
        $this->assertSame(1, $this->game->turns->run());
        $this->assertSame('resolved', $this->turn($round, 1)['status']);
        $this->assertSame([], $this->turn($round, 2), 'no turn 2');
        $this->assertNull($this->game->turns->open($round));
        $this->assertSame('resolved', $this->game->turns->latest($round)['status']);
    }

    public function testAnEndedRoundIsNotSettled(): void
    {
        $round = $this->round();
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :r", ['r' => $round]);
        $this->clock->set(self::at(0, 21));
        $this->assertSame([], $this->game->turns->due());
        $this->assertFalse($this->game->turns->settle($round, 1));
        $this->assertSame('open', $this->turn($round, 1)['status']);
    }

    public function testAFailedSettlementLeavesTheTurnOpenForTheNextRun(): void
    {
        $round = $this->round();
        $this->clock->set(self::at(0, 20));
        $log = (string)ini_set('error_log', '/dev/null');   // the failure is logged, as it is for any failed run
        $this->db()->execute('CREATE TRIGGER ord_turns_break BEFORE INSERT ON ord_turns FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'broken\'');
        try {
            $this->assertThrows(\Throwable::class, fn() => $this->game->turns->run());
            $this->assertSame('open', $this->turn($round, 1)['status'], 'the turn is not half settled');
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'orders_turn_settled'"));
        } finally {
            $this->db()->execute('DROP TRIGGER ord_turns_break');
            ini_set('error_log', $log);
        }
        $this->assertSame(1, $this->game->turns->run(), 'the next run settles it');
    }

    public function testTheRoundsEndClearsTheFamilysTables(): void
    {
        $round = $this->round();
        $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => 'ann', 'e' => 'ann@example.test', 'p' => 'x']);
        $user = (int)$this->db()->lastInsertId();
        $this->db()->execute("INSERT INTO ord_sides (round_id, user_id, seat, name, joined_at, state) VALUES (:r, :u, 'north', 'Northern', 0, '{}')", ['r' => $round, 'u' => $user]);
        $side = (int)$this->db()->lastInsertId();
        $this->db()->execute("INSERT INTO ord_units (round_id, side_id, type, created_turn, state) VALUES (:r, :s, 'footman', 1, '{}')", ['r' => $round, 's' => $side]);
        $unit = (int)$this->db()->lastInsertId();
        $this->db()->execute("INSERT INTO ord_orders (round_id, turn_no, unit_id, side_id, type, place, updated_at) VALUES (:r, 1, :u, :s, 'move', '1_0', 0)", ['r' => $round, 'u' => $unit, 's' => $side]);
        $this->db()->execute("INSERT INTO ord_side_orders (round_id, turn_no, side_id, slot, type, place, updated_at) VALUES (:r, 1, :s, 1, 'muster', '1_0', 0)", ['r' => $round, 's' => $side]);
        $this->db()->execute("INSERT INTO ord_results (round_id, turn_no, unit_id, start_place, end_place, applied, outcome) VALUES (:r, 1, :u, '0_0', '1_0', '{}', 'moved')", ['r' => $round, 'u' => $unit]);
        $this->db()->execute("INSERT INTO ord_events (round_id, turn_no, kind, place_a, actors) VALUES (:r, 1, 'move', '0_0', '[]')", ['r' => $round]);
        $this->db()->execute("INSERT INTO ord_reports (side_id, turn_no, round_id, body, created_at) VALUES (:s, 1, :r, '{}', 0)", ['s' => $side, 'r' => $round]);
        $this->db()->execute("INSERT INTO ord_control (round_id, place_key, side_id, since_turn) VALUES (:r, '0_0', :s, 1)", ['r' => $round, 's' => $side]);

        $this->game->rounds->end($round, 'admin');

        foreach (['ord_sides', 'ord_units', 'ord_turns', 'ord_orders', 'ord_side_orders', 'ord_results', 'ord_events', 'ord_reports', 'ord_control'] as $table) {
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table"), "$table is cleared with the round");
        }
        $this->assertSame('ended', $this->db()->fetchValue('SELECT status FROM rounds WHERE round_id = :r', ['r' => $round]));
    }

    // ------------------------------------------------------------------ the rest of the contract

    public function testRoundModifiersGoalsAndSeasonsAreRefused(): void
    {
        $this->assertSame([], $this->game->chooseModifiers([]));
        $this->assertThrows(GameError::class, fn() => $this->game->chooseModifiers(['plague']));
        $this->assertThrows(GameError::class, fn() => $this->game->chooseGoal('land', 10));
        $this->assertThrows(GameError::class, fn() => $this->game->chooseSeason('winter'));
    }

    public function testRankingsStandingsAndTheRoundsInPlay(): void
    {
        $round = $this->round();
        foreach (['ann' => 30, 'bob' => 50, 'cat' => 10] as $name => $score) {
            $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => $name, 'e' => "$name@example.test", 'p' => 'x']);
            $this->db()->execute("INSERT INTO ord_sides (round_id, user_id, name, status, joined_at, score, state) VALUES (:r, :u, :n, :st, 0, :s, '{}')",
                ['r' => $round, 'u' => $this->db()->lastInsertId(), 'n' => ucfirst($name), 'st' => $name === 'cat' ? 'out' : 'active', 's' => $score]);
        }
        // the scores above stand for a round that has run: a round whose first turn has not settled is scored again when it ends
        $this->db()->execute("UPDATE ord_turns SET status = 'resolved' WHERE round_id = :r", ['r' => $round]);
        $rows = $this->game->rankings($round, 10);
        $this->assertSame(['Bob', 'Ann'], array_column($rows, 'name'), 'best first, and a side that is out is left out');
        $this->assertSame([1, 2], array_column($rows, 'rank'));
        $this->assertSame(2, $this->game->playerCount($round));
        $this->assertSame(2, $this->game->inPlay($this->db(), $round));
        $standings = $this->game->finalStandings($this->db(), $round);
        $this->assertSame(['Bob', 'Ann', 'Cat'], array_column($standings, 'name'), 'the final standings keep a side that is out, last');
        $this->assertSame('bob', $standings[0]['player']);
        $hall = $this->game->hallOfFame($this->db(), $round);
        $this->assertSame([50, 30, 10], array_column($hall, 'value'));
        $this->assertSame(['land', 'population', 'networth', 'title_points'], $this->game->rankingsHide());
    }

    public function testTheModuleHostRefusesAndTheStateIsAnswered(): void
    {
        $round = $this->round();
        $e = $this->assertThrows(GameError::class, fn() => $this->game->moduleHost('chronicle')->forEmpire(1, static fn() => null));
        $this->assertSame('module_off', $e instanceof GameError ? $e->key : '');
        $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => 'ann', 'e' => 'ann@example.test', 'p' => 'x']);
        $user = (int)$this->db()->lastInsertId();
        $state = $this->game->apiState($user);
        $this->assertNull($state['side']);
        $this->assertSame(1, $state['turn']['turn_no']);
        $this->assertNull($this->game->mapSubject($user));
        $this->assertFalse($this->game->hasEmpire($user));
        $this->assertSame('/orders', $this->game->homePath());
        $this->assertSame($round, $this->game->rounds->current()['round_id']);
    }
}
