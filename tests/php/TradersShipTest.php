<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Scheduler;
use RealmForge\Traders\Game;
use RealmForge\Traders\Plotter;
use RealmForge\Traders\Rulesets\ConfigTradersRuleset;

require_once __DIR__ . '/TradersDice.php';

/**
 * A captain's ship in a running round (docs/TRADERS_PLAN.md, phase 2 part 2; docs/TRADERS_PARITY.md rows U-13 to U-31), against a
 * database: signing up, the turns a ship earns and spends, warp jumps with whole and fractional costs, the course plotter and the autopilot,
 * free flight, both scans, the explored record, the galactic date, the inbox reminder, the rankings, the fog on the galaxy map, the round's
 * end, and the same actions through the JSON API. Every action is one transaction, so a refusal leaves the ship as it was.
 *
 * The clock is fixed at a round's start and moved by hand. The test ruleset's ships start with 100 turns, earn 2 every 2 minutes up to 200
 * and pay a turn a jump; its free flight goes 10 light-years a turn and its long-range scan costs a turn and reaches 2 jumps.
 */
final class TradersShipTest extends DbTestCase
{
    protected const RULESET = 'traderstest';
    private const START = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private int $round = 0;
    private int $users = 0;

    public function setUp(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->db()->execute('DELETE FROM scheduler_tasks');
        $this->users = 0;
        $this->clock = new Clock(self::START);
        $this->start();
    }

    /** @param array<string,mixed> $changes sections of the test ruleset to replace */
    private function start(array $changes = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->game = new Game($this->db(), new ConfigTradersRuleset(array_replace(Rulesets::load(self::RULESET), $changes)), static::$config,
            $this->clock, new TradersDice(11));
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    /** The test ruleset's travel section with some of its settings replaced. @return array<string,mixed> */
    private static function travel(array $changes): array
    {
        return ['travel' => array_replace(Rulesets::load(self::RULESET)['travel'], $changes)];
    }

    private function user(string $name = 'cap'): int
    {
        $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)',
            ['n' => $name . ++$this->users, 'e' => "$name{$this->users}@example.test", 'p' => 'x']);
        return $this->db()->lastInsertId();
    }

    /** A new ship for a new player; returns [user id, ship id]. */
    private function ship(string $name = 'Wayfarer'): array
    {
        $user = $this->user();
        return [$user, $this->game->ships->create($this->round, $user, $name)['ship_id']];
    }

    private function row(int $shipId): array
    {
        return $this->db()->fetchOne('SELECT * FROM tr_ships WHERE ship_id = :s', ['s' => $shipId]) ?? [];
    }

    private function refused(callable $do, string $key): GameError
    {
        $e = $this->assertThrows(GameError::class, $do);
        $this->assertSame($key, $e->key);
        return $e;
    }

    /** @return array<int,list<int>> every sector's links */
    private function web(): array
    {
        $near = [];
        foreach ($this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r', ['r' => $this->round]) as $l) {
            $near[(int)$l['place_a']][] = (int)$l['place_b'];
        }
        foreach ($near as &$list) {
            sort($list);
        }
        return $near;
    }

    /** A sector exactly $jumps jumps from sector 1, the lowest numbered. */
    private function away(int $jumps): int
    {
        foreach (Plotter::within($this->web(), 1, $jumps, 1000) as $s) {
            if ($s['jumps'] === $jumps) {
                return $s['sector'];
            }
        }
        throw new \LogicException("no sector $jumps jumps away");
    }

    private function setTurns(int $shipId, int $turns): void
    {
        $this->db()->execute('UPDATE tr_ships SET turns = :t, turns_at = :a, acted_at = :b WHERE ship_id = :s', ['t' => $turns, 'a' => $this->clock->now(), 'b' => $this->clock->now(), 's' => $shipId]);
    }

    private function overview(int $user): array
    {
        return $this->game->overview($user)['ship'] ?? [];
    }

    // ------------------------------------------------------------------ signing up

    public function testTheGameSignsShipsUpOnceAUniverseExists(): void
    {
        $this->assertTrue($this->game->signupOpen());
        $user = $this->user();
        $this->assertFalse($this->game->hasEmpire($user));
        $made = $this->game->ships->create($this->round, $user, 'Wayfarer');
        $this->assertSame('Wayfarer', $made['name']);
        $this->assertSame(1, $made['sector']);
        $this->assertTrue($this->game->hasEmpire($user));
        $row = $this->row($made['ship_id']);
        $this->assertSame([1, 100, 1, 0], [(int)$row['sector_no'], (int)$row['turns'], (int)$row['score'], (int)$row['turns_used']]);
        $this->assertSame('1.00', $row['turn_multiplier']);
        $this->assertSame(1, $this->game->explored->count($made['ship_id']), 'the sector it starts in is explored');
        $this->assertSame(1, $this->game->playerCount($this->round));
        $this->assertSame(1, $this->game->activePlayerCount($this->round, 0));
        $news = $this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE round_id = :r AND event = 'traders_joined'", ['r' => $this->round]);
        $this->assertSame(1, (int)$news);
    }

    public function testASignUpIsRefusedForEveryReasonItHas(): void
    {
        [$user] = $this->ship('Wayfarer');
        $this->refused(fn() => $this->game->ships->create($this->round, $user, 'Second'), 'has_ship');
        $other = $this->user();
        $this->refused(fn() => $this->game->ships->create($this->round, $other, 'Wayfarer'), 'ship_name_taken');
        foreach (['ab', 'a', '', '  ', 'Two  spaces', 'Bad<name>', str_repeat('x', 33)] as $bad) {
            $this->refused(fn() => $this->game->ships->create($this->round, $other, $bad), 'bad_ship_name');
        }
        $this->refused(fn() => $this->game->ships->create(999999, $other, 'Nowhere'), 'no_round');
        $this->assertSame(1, $this->game->playerCount($this->round), 'no refused sign-up left a ship');
    }

    public function testNoShipCanJoinWithoutAUniverseOrInARoundThatIsOver(): void
    {
        $user = $this->user();
        $this->game->universe->purge($this->round);
        $this->assertFalse($this->game->signupOpen(), 'no universe, no sign-up');
        $this->refused(fn() => $this->game->ships->create($this->round, $user, 'Wayfarer'), 'no_universe_yet');
        $this->start();
        $this->assertTrue($this->game->signupOpen());
        $this->clock->set(self::START + 11 * 86400);
        $this->assertFalse($this->game->signupOpen(), 'the round has run out');
        $this->refused(fn() => $this->game->ships->create($this->round, $user, 'Wayfarer'), 'ship_signup_closed');
    }

    public function testAShipLocksTheUniverseAgainstBeingMadeAgain(): void
    {
        $this->assertFalse($this->game->universe->locked($this->round));
        $this->ship();
        $this->assertTrue($this->game->universe->locked($this->round));
        $e = $this->assertThrows(GameError::class, fn() => $this->game->universe->regenerate($this->round));
        $this->assertSame('map_locked', $e->key);
    }

    // ------------------------------------------------------------------ turns

    public function testTurnsAreEarnedAsTimePassesAndHeldAtTheCap(): void
    {
        [$user, $id] = $this->ship();
        $this->clock->set(self::START + 10 * 60);
        $this->assertSame(110, $this->overview($user)['turns']['held'], 'five ticks of two turns');
        $this->assertSame(100, (int)$this->row($id)['turns'], 'looking does not pay');
        $this->clock->set(self::START + 3 * 3600);
        $this->assertSame(200, $this->overview($user)['turns']['held'], 'held at the cap');
        $this->assertTrue($this->overview($user)['turns']['full']);
    }

    public function testMissedTicksArePaidInTheActionThatNextSeesTheShip(): void
    {
        [, $id] = $this->ship();
        $this->clock->set(self::START + 60 * 60 + 59);
        $this->game->scans->local($id);
        $row = $this->row($id);
        $this->assertSame(160, (int)$row['turns'], 'thirty ticks of two turns');
        $this->assertSame(self::START + 3600, (int)$row['turns_at'], 'the next tick counts from the last one paid, not from now');
        $this->assertSame(self::START + 3659, (int)$row['acted_at']);
        $this->game->scans->local($id);
        $this->assertSame(160, (int)$this->row($id)['turns'], 'nothing is paid twice');
    }

    public function testAShipOfACaptainGoneForMoreThanTheActiveWindowStopsEarning(): void
    {
        $this->start(['turns' => ['per_tick' => 2, 'tick_minutes' => 2, 'cap' => 5000, 'active_days' => 1, 'warn_percent' => 90], 'ship' => ['start_turns' => 0]]);
        [, $id] = $this->ship();
        $this->db()->execute('UPDATE rounds SET ends_at = :e', ['e' => self::START + 100 * 86400]);
        $this->clock->set(self::START + 5 * 86400);
        $this->game->scans->local($id);
        $this->assertSame(720 * 2, (int)$this->row($id)['turns'], 'one day of ticks and no more');
    }

    public function testTheShipsPageWarnsFromNinetyPercentAndSaysWhenItIsFull(): void
    {
        [$user, $id] = $this->ship();
        $this->setTurns($id, 179);
        $this->assertFalse($this->overview($user)['turns']['near']);
        $this->assertSame([], $this->game->notes($user));
        $this->setTurns($id, 180);
        $turns = $this->overview($user)['turns'];
        $this->assertTrue($turns['near']);
        $this->assertSame(10 * 120, $turns['full_in']);
        $this->assertContains('180', $this->game->notes($user)[0]);
        $this->setTurns($id, 200);
        $this->assertContains('200', $this->game->notes($user)[0]);
    }

    public function testTheReminderIsSentOnceWhenTurnsFillToThoseWhoAskedForIt(): void
    {
        [$asked, $a] = $this->ship('Asked');
        [$quiet] = $this->ship('Quiet');
        $this->assertFalse($this->overview($asked)['reminder']);
        $this->game->ships->setReminder($asked, true);
        $this->assertTrue($this->overview($asked)['reminder']);
        $this->assertSame(0, $this->game->ships->remind(), 'not full yet');
        $this->clock->set(self::START + 3 * 3600);
        $this->assertSame(1, $this->game->ships->remind());
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM messages WHERE recipient_id = :u', ['u' => $asked]));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM messages WHERE recipient_id = :u', ['u' => $quiet]));
        $this->assertSame(0, $this->game->ships->remind(), 'once for each time it fills');
        $this->game->travel->jump($a, $this->web()[1][0]);
        $this->assertSame(0, (int)$this->row($a)['turns_warned'], 'a ship that spends turns is told again when it next fills');
        $this->clock->set(self::START + 6 * 3600);
        $this->assertSame(1, $this->game->ships->remind());
        $this->game->ships->setReminder($asked, false);
        $this->assertFalse($this->overview($asked)['reminder']);
    }

    public function testTheReminderTaskIsRegistered(): void
    {
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertTrue(in_array('traders_reminders', $scheduler->taskNames(), true));
    }

    // ------------------------------------------------------------------ warp jumps

    public function testAJumpFollowsALinkCostsATurnAndExploresTheSector(): void
    {
        [$user, $id] = $this->ship();
        $to = $this->web()[1][0];
        $jump = $this->game->travel->jump($id, $to);
        $this->assertSame([1, $to, 1, 99], [$jump['from'], $jump['to'], $jump['spent'], $jump['turns']]);
        $this->assertSame($to, $jump['sector']['sector']);
        $row = $this->row($id);
        $this->assertSame([$to, 99, 1, 2], [(int)$row['sector_no'], (int)$row['turns'], (int)$row['turns_used'], (int)$row['score']]);
        $this->game->travel->jump($id, 1);
        $this->assertSame(2, (int)$this->row($id)['score'], 'going back to a sector it knows scores nothing');
        $this->assertSame(98, (int)$this->row($id)['turns']);
        $this->assertSame(2, $this->overview($user)['explored']);
    }

    public function testAJumpNeedsALink(): void
    {
        [, $id] = $this->ship();
        $far = $this->away(2);
        $e = $this->refused(fn() => $this->game->travel->jump($id, $far), 'not_linked');
        $this->assertSame(['from' => '1', 'to' => (string)$far], $e->params, 'sector numbers go in as text, so no thousands separator is put in them');
        $this->refused(fn() => $this->game->travel->jump($id, 999), 'no_such_sector');
        $this->refused(fn() => $this->game->travel->jump($id, 0), 'no_such_sector');
        $this->refused(fn() => $this->game->travel->jump($id, 1), 'already_there');
    }

    public function testARefusedActionLeavesTheShipExactlyAsItWas(): void
    {
        [, $id] = $this->ship();
        $this->clock->set(self::START + 3600);
        $before = $this->row($id);
        $this->refused(fn() => $this->game->travel->jump($id, $this->away(2)), 'not_linked');
        $this->assertSame($before, $this->row($id), 'the turns it was owed were not paid either, since the action failed');
        $this->setTurns($id, 0);
        $before = $this->row($id);
        $e = $this->refused(fn() => $this->game->travel->jump($id, $this->web()[1][0]), 'not_enough_turns');
        $this->assertSame(['need' => 1, 'have' => 0], $e->params);
        $this->assertSame($before, $this->row($id));
        $this->assertSame(1, $this->game->explored->count($id));
    }

    public function testNothingCanBeDoneWithAShipOfAnEndedRoundOrOneThatDoesNotExist(): void
    {
        [, $id] = $this->ship();
        $this->refused(fn() => $this->game->travel->jump(999999, 2), 'no_ship');
        $this->clock->set(self::START + 11 * 86400);
        $this->refused(fn() => $this->game->travel->jump($id, $this->web()[1][0]), 'round_closed');
        $this->refused(fn() => $this->game->scans->local($id), 'round_closed');
    }

    public function testAJumpThatCostsAHalfTurnCarriesTheHalf(): void
    {
        $this->start(['ship' => ['start_turns' => 100, 'turn_multiplier' => 0.5]]);
        [$user, $id] = $this->ship();
        $to = $this->web()[1][0];
        $this->assertSame(0.5, $this->overview($user)['turn_multiplier']);
        $this->assertSame(0, $this->game->travel->jump($id, $to)['spent'], 'the first jump costs nothing whole, and the half is carried');
        $this->assertSame([100, 50], [(int)$this->row($id)['turns'], (int)$this->row($id)['turn_frac']]);
        $this->assertSame(1, $this->game->travel->jump($id, 1)['spent'], 'the second pays the turn');
        $this->assertSame([99, 0], [(int)$this->row($id)['turns'], (int)$this->row($id)['turn_frac']]);
        for ($i = 0; $i < 8; $i++) {
            $this->game->travel->jump($id, $i % 2 === 0 ? $to : 1);
        }
        $this->assertSame(95, (int)$this->row($id)['turns'], 'ten jumps in all cost five turns');
        $this->assertSame(5, (int)$this->row($id)['turns_used']);
        $this->assertSame(0, (int)$this->row($id)['turn_frac']);
    }

    public function testADearShipPaysMoreForEveryJump(): void
    {
        $this->start(['ship' => ['start_turns' => 100, 'turn_multiplier' => 2.5]]);
        [, $id] = $this->ship();
        $to = $this->web()[1][0];
        $this->assertSame(2, $this->game->travel->jump($id, $to)['spent'], 'two and a half: two turns, and the half is carried');
        $this->assertSame(3, $this->game->travel->jump($id, 1)['spent'], 'the carried half and the next two and a half make three');
        $this->assertSame([95, 0, 5], [(int)$this->row($id)['turns'], (int)$this->row($id)['turn_frac'], (int)$this->row($id)['turns_used']]);
    }

    // ------------------------------------------------------------------ the plotter and the autopilot

    public function testThePlotterGivesTheShortestCourseAndItsCostAndChangesNothing(): void
    {
        [, $id] = $this->ship();
        $to = $this->away(3);
        $before = $this->row($id);
        $plot = $this->game->travel->plot($id, $to);
        $this->assertSame(3, $plot['jumps']);
        $this->assertSame(3, $plot['turns']);
        $this->assertSame([100, true, 20], [$plot['have'], $plot['enough'], $plot['max_jumps']]);
        $this->assertSame($to, $plot['route'][2]['sector']);
        $this->assertSame(3, count($plot['route']));
        $this->assertSame(count(Plotter::route($this->web(), 1, $to, 20) ?? []), $plot['jumps'], 'as short as the plotter finds');
        $at = 1;
        foreach ($plot['route'] as $step) {
            $this->assertTrue(in_array($step['sector'], $this->web()[$at], true), "$at is linked to {$step['sector']}");
            $at = $step['sector'];
        }
        $this->assertSame($before, $this->row($id));
        $this->refused(fn() => $this->game->travel->plot($id, 1), 'already_there');
        $this->refused(fn() => $this->game->travel->plot($id, 5000), 'no_such_sector');
    }

    public function testThePlotterKnowsTheTurnsItWouldTakeOfAShipWithAHalfTurnJump(): void
    {
        $this->start(['ship' => ['start_turns' => 100, 'turn_multiplier' => 0.5]]);
        [, $id] = $this->ship();
        $plot = $this->game->travel->plot($id, $this->away(3));
        $this->assertSame([3, 1], [$plot['jumps'], $plot['turns']], 'three half-turn jumps are a turn and a half, and the last half is carried');
    }

    public function testACourseLongerThanTheRulesetsLimitIsNotPlotted(): void
    {
        $this->start(self::travel(['max_jumps' => 2]));
        [, $id] = $this->ship();
        $this->assertSame(2, $this->game->travel->plot($id, $this->away(2))['jumps']);
        $e = $this->refused(fn() => $this->game->travel->plot($id, $this->away(3)), 'route_too_long');
        $this->assertSame(['max' => 2], $e->params);
        $this->refused(fn() => $this->game->travel->autopilot($id, $this->away(3)), 'route_too_long');
    }

    public function testTheAutopilotFliesTheCourseAndStopsWhereTheTurnsRunOut(): void
    {
        [$user, $id] = $this->ship();
        $to = $this->away(3);
        $done = $this->game->travel->autopilot($id, $to);
        $this->assertSame([3, $to, 3, 97, null], [$done['moved'], $done['at'], $done['spent'], $done['turns'], $done['stopped']]);
        $this->assertSame($to, (int)$this->row($id)['sector_no']);
        $this->assertSame(4, (int)$this->row($id)['score'], 'every sector along the way is explored');
        $this->assertSame(4, $this->overview($user)['explored']);

        [, $short] = $this->ship('Short');
        $this->setTurns($short, 2);
        $stopped = $this->game->travel->autopilot($short, $to);
        $this->assertSame([2, 'turns', 0], [$stopped['moved'], $stopped['stopped'], $stopped['turns']]);
        $this->assertSame($stopped['route'][1]['sector'], $stopped['at']);
        $this->assertSame($stopped['at'], (int)$this->row($short)['sector_no'], 'it stays where it stopped');
        $this->assertSame(3, (int)$this->row($short)['score']);
        $e = $this->refused(fn() => $this->game->travel->autopilot($short, $to), 'not_enough_turns');
        $this->assertSame(['need' => 1, 'have' => 0], $e->params, 'a ship that cannot make even the first jump is refused, not stopped');
    }

    public function testAnAutopilotCourseIsOneTransaction(): void
    {
        [, $id] = $this->ship();
        $db = $this->db();
        $db->execute('DROP TRIGGER IF EXISTS fail_third_explore');
        // a third sector cannot be written, so the whole course must be undone
        $db->execute("CREATE TRIGGER fail_third_explore BEFORE INSERT ON tr_explored FOR EACH ROW
            BEGIN IF (SELECT COUNT(*) FROM tr_explored WHERE ship_id = NEW.ship_id) >= 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no more'; END IF; END");
        try {
            $before = $this->row($id);
            $this->assertThrows(\PDOException::class, fn() => $this->game->travel->autopilot($id, $this->away(3)));
            $this->assertSame($before, $this->row($id), 'the ship is where it was with the turns it had');
            $this->assertSame(1, $this->game->explored->count($id));
        } finally {
            $db->execute('DROP TRIGGER IF EXISTS fail_third_explore');
        }
    }

    // ------------------------------------------------------------------ free flight

    private function lightYears(int $a, int $b): float
    {
        $rows = $this->db()->fetchAll('SELECT place_key, x, y FROM map_places WHERE round_id = :r AND place_key IN (:a, :b)',
            ['r' => $this->round, 'a' => (string)$a, 'b' => (string)$b]);
        $p = array_column($rows, null, 'place_key');
        return hypot((float)$p[(string)$a]['x'] - (float)$p[(string)$b]['x'], (float)$p[(string)$a]['y'] - (float)$p[(string)$b]['y']);
    }

    /** What a free flight between two sectors costs at a speed and multiplier, worked out here the long way. */
    private function flightCost(int $a, int $b, float $speed = 10, float $multiplier = 1): int
    {
        return max(1, (int)ceil(round($this->lightYears($a, $b) / $speed * $multiplier, 6)));
    }

    public function testAFreeFlightCostsTheDistanceOverTheSpeedRoundedUp(): void
    {
        [, $id] = $this->ship();
        $to = $this->away(3);
        $need = $this->flightCost(1, $to);
        $this->assertTrue($need > 1, 'the test wants a flight that is more than one turn');
        $flight = $this->game->travel->fly($id, $to);
        $this->assertSame($need, $flight['spent']);
        $this->assertSame(100 - $need, (int)$this->row($id)['turns']);
        $this->assertSame($to, (int)$this->row($id)['sector_no']);
        $this->assertSame(round($this->lightYears(1, $to), 1), $flight['distance']);
        $this->assertSame(2, (int)$this->row($id)['score'], 'only the sector it lands in is explored');
    }

    public function testAFreeFlightCostsMoreForADearShipAndWithTheRulesetsMultiplier(): void
    {
        $to = 0;
        $this->start(['ship' => ['start_turns' => 200, 'turn_multiplier' => 2]]);
        [, $id] = $this->ship();
        $to = $this->away(3);
        $this->assertSame($this->flightCost(1, $to) * 2, $this->game->travel->fly($id, $to)['spent']);
        $this->start(self::travel(['free_flight' => ['enabled' => true, 'speed' => 10, 'cost_multiplier' => 3]]));
        [, $id] = $this->ship();
        $this->assertSame($this->flightCost(1, $to, 10, 3), $this->game->travel->fly($id, $to)['spent']);
    }

    public function testFreeFlightIsASwitchOfTheRuleset(): void
    {
        $this->start(self::travel(['free_flight' => ['enabled' => false, 'speed' => 10, 'cost_multiplier' => 1]]));
        [$user, $id] = $this->ship();
        $this->refused(fn() => $this->game->travel->fly($id, $this->away(2)), 'free_flight_off');
        $this->assertFalse($this->overview($user)['free_flight']);
        $this->assertSame(1, (int)$this->row($id)['sector_no']);
    }

    public function testAFreeFlightNeedsTheTurnsForIt(): void
    {
        [, $id] = $this->ship();
        $this->setTurns($id, 0);
        $e = $this->refused(fn() => $this->game->travel->fly($id, $this->away(3)), 'not_enough_turns');
        $this->assertTrue($e->params['need'] >= 1);
        $this->assertSame(1, (int)$this->row($id)['sector_no']);
    }

    // ------------------------------------------------------------------ scans and the explored record

    public function testTheLocalScanIsFreeAndListsLinksAndOtherShips(): void
    {
        [, $a] = $this->ship('Alpha');
        [, $b] = $this->ship('Bravo');
        $scan = $this->game->scans->local($a);
        $this->assertSame(1, $scan['sector']['sector']);
        $this->assertSame($this->web()[1], array_column($scan['links'], 'sector'));
        $this->assertSame([['ship_id' => $b, 'name' => 'Bravo']], $scan['ships']);
        $this->assertSame(100, (int)$this->row($a)['turns']);
        $this->assertSame(0, (int)$this->row($a)['turns_used']);
        $this->game->travel->jump($b, $this->web()[1][0]);
        $this->assertSame([], $this->game->scans->local($a)['ships']);
    }

    public function testTheLongRangeScanCostsATurnAndShowsTheSectorsWithinReach(): void
    {
        [$user, $id] = $this->ship();
        $scan = $this->game->scans->long($id);
        $within = Plotter::within($this->web(), 1, 2, 150);
        $this->assertSame([2, 1, 99], [$scan['reach'], $scan['spent'], $scan['turns']]);
        $this->assertSame(array_column($within, 'sector'), array_column($scan['sectors'], 'sector'));
        $this->assertSame(array_column($within, 'jumps'), array_column($scan['sectors'], 'jumps'));
        $first = $scan['sectors'][0];
        $this->assertSame(count($this->web()[$first['sector']]), $first['links']);
        $this->assertSame(1 + count($within), $this->game->explored->count($id), 'everything it saw is explored');
        $this->assertSame(1 + count($within), (int)$this->row($id)['score']);
        $seen = array_column($this->game->explored->all($id), null, 'sector');
        $this->assertTrue($seen[1]['visited']);
        $this->assertFalse($seen[$within[0]['sector']]['visited'], 'seen from afar is not visited');
        $this->game->travel->jump($id, $within[0]['sector']);
        $now = array_column($this->game->explored->all($id), null, 'sector');
        $this->assertTrue($now[$within[0]['sector']]['visited'], 'going there makes it visited');
        $this->assertSame(1 + count($within), (int)$this->row($id)['score'], 'and it was already counted');
        $this->assertSame(1 + count($within), $this->overview($user)['explored']);
    }

    public function testTheLongRangeScanIsASwitchWithItsOwnCostAndReach(): void
    {
        $this->start(self::travel(['long_range_scan' => ['enabled' => false, 'cost' => 1, 'reach' => 2, 'limit' => 150]]));
        [, $id] = $this->ship();
        $this->refused(fn() => $this->game->scans->long($id), 'scan_off');
        $this->start(self::travel(['long_range_scan' => ['enabled' => true, 'cost' => 3, 'reach' => 1, 'limit' => 2]]));
        [, $id] = $this->ship();
        $scan = $this->game->scans->long($id);
        $this->assertSame(3, $scan['spent']);
        $this->assertSame(2, count($scan['sectors']), 'the limit holds');
        $this->assertSame([1, 1], array_column($scan['sectors'], 'jumps'), 'and the reach is one jump');
        $this->setTurns($id, 2);
        $e = $this->refused(fn() => $this->game->scans->long($id), 'not_enough_turns');
        $this->assertSame(['need' => 3, 'have' => 2], $e->params);
    }

    public function testTheExploredRecordIsOneRowPerShipAndSectorAndKeepsWhenItWasFirstSeen(): void
    {
        [, $id] = $this->ship();
        $to = $this->web()[1][0];
        $this->clock->set(self::START + 100);
        $this->game->scans->long($id);
        $first = $this->db()->fetchOne('SELECT * FROM tr_explored WHERE ship_id = :s AND sector_no = :n', ['s' => $id, 'n' => $to]);
        $this->assertSame([self::START + 100, 0], [(int)$first['first_seen'], (int)$first['visited']]);
        $this->clock->set(self::START + 200);
        $this->game->travel->jump($id, $to);
        $later = $this->db()->fetchOne('SELECT * FROM tr_explored WHERE ship_id = :s AND sector_no = :n', ['s' => $id, 'n' => $to]);
        $this->assertSame([self::START + 100, self::START + 200, 1], [(int)$later['first_seen'], (int)$later['last_seen'], (int)$later['visited']]);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_explored WHERE ship_id = :s AND sector_no = :n', ['s' => $id, 'n' => $to]));
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute(
            'INSERT INTO tr_explored (ship_id, sector_no, first_seen, last_seen, visited) VALUES (:s, :n, 0, 0, 0)', ['s' => $id, 'n' => $to]));
    }

    public function testTheGalaxyMapShowsEveryoneEverythingUnlessTheRulesetAsksForFog(): void
    {
        [$user] = $this->ship();
        $this->assertSame(null, $this->game->mapSubject($user), 'with no fog the ship is not the map\'s business');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_occupants WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(60, count($this->game->map()->view($this->round, null)['places']));

        $this->start(self::travel(['fog' => 'explored']));
        [$user, $id] = $this->ship();
        $subject = $this->game->mapSubject($user);
        $this->assertSame(['kind' => 'empire', 'ref' => $id], $subject);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_occupants WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(1, count($this->game->map()->view($this->round, $subject)['places']), 'a new ship has seen its own sector');
        $scan = $this->game->scans->long($id);
        $this->assertSame(1 + count($scan['sectors']), count($this->game->map()->view($this->round, $subject)['places']));
        $to = $this->web()[1][0];
        $this->game->travel->jump($id, $to);
        $this->assertSame((string)$to, (string)$this->db()->fetchValue('SELECT place_key FROM map_occupants WHERE round_id = :r', ['r' => $this->round]),
            'the map follows the ship');
    }

    public function testTheRoundPageSettingsDescribeTheTurnsAndTheTravel(): void
    {
        $sections = $this->game->roundInfo($this->round);
        $this->assertSame(['round', 'pace'], array_column($sections, 'key'));
        $rows = array_column($sections[1]['rows'], null, 'key');
        $this->assertSame(['turns', 'turn_cap', 'start_turns', 'max_jumps', 'free_flight', 'long_range_scan', 'fog'], array_keys($rows));
        $this->assertSame(200, $rows['turn_cap']['data']);
        $this->assertSame(100, $rows['start_turns']['data']);
        $this->assertSame('2 turns every 2 minutes', $rows['turns']['value']);
        $this->assertSame('On', $rows['free_flight']['value']);
        $this->assertSame(true, $rows['long_range_scan']['data']);
    }

    // ------------------------------------------------------------------ the galactic date

    public function testTheGalacticDateCountsFromTheRoundsStart(): void
    {
        [$user] = $this->ship();
        $this->assertSame('0.00', $this->game->overview($user)['gsd']['text']);
        $this->clock->set(self::START + 2 * 86400 + 25 * 864);
        $state = $this->game->overview($user);
        $this->assertSame('2.25', $state['gsd']['text']);
        $this->assertSame('2.25', $state['ship']['gsd']['text']);
        $this->assertSame('2.25', $this->game->apiState($user)['gsd']['text']);
    }

    // ------------------------------------------------------------------ rankings, the round's end

    public function testShipsAreRankedByTheSectorsTheyHaveExploredThenByTurnsUsed(): void
    {
        [, $a] = $this->ship('Alpha');
        $this->ship('Bravo');
        [, $c] = $this->ship('Charlie');
        $to = $this->web()[1][0];
        $this->game->travel->jump($a, $to);
        $this->game->travel->jump($a, 1);
        $this->game->travel->jump($c, $to);
        $rows = $this->game->rankings($this->round, 10);
        $this->assertSame(['Charlie', 'Alpha', 'Bravo'], array_column($rows, 'name'), 'Alpha and Charlie both explored one more sector, Charlie used fewer turns');
        $this->assertSame([1, 2, 3], array_column($rows, 'rank'));
        $this->assertSame([2, 2, 1], array_column($rows, 'score'));
        $byTurns = $this->game->rankings($this->round, 10, 'turns_used');
        $this->assertSame(['Alpha', 'Charlie', 'Bravo'], array_column($byTurns, 'name'), 'the sort that puts the most turns spent first');
        $this->assertSame(2, $byTurns[0]['columns']['turns_used']);
        $this->assertSame(1, count($this->game->rankings($this->round, 1)), 'a limit cuts the list');
    }

    public function testShipsLevelOnEverythingShareAPlace(): void
    {
        $this->ship('Alpha');
        $this->ship('Bravo');
        $this->assertSame([1, 1], array_column($this->game->rankings($this->round, 10), 'rank'));
    }

    public function testTheRoundsEndKeepsItsStandingsAndClearsTheShips(): void
    {
        [$user, $id] = $this->ship('Alpha');
        $this->game->travel->jump($id, $this->web()[1][0]);
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_ships'));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_explored'));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $this->round]));
        $results = $this->game->rounds->results($this->round);
        $this->assertSame('Alpha', $results[0]['name']);
        $this->assertSame(2, $results[0]['score']);
        $this->assertFalse($this->game->hasEmpire($user), 'no round is running');
        $this->start();
        $this->assertFalse($this->game->hasEmpire($user), 'a new round begins without a ship: the captain signs up again');
        $again = $this->game->ships->create($this->round, $user, 'Alpha');
        $this->assertSame(1, $again['sector'], 'in sector 1');
        $this->assertSame(100, (int)$this->row($again['ship_id'])['turns']);
    }

    public function testAShipGoesWithItsPlayerAndItsRound(): void
    {
        [$user, $id] = $this->ship();
        $this->db()->execute('DELETE FROM users WHERE user_id = :u', ['u' => $user]);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_ships'));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_explored WHERE ship_id = :s', ['s' => $id]));
    }

    public function testTheDatabaseHoldsToOneShipAndOneNamePerRound(): void
    {
        [$user] = $this->ship('Alpha');
        $other = $this->user();
        $insert = 'INSERT INTO tr_ships (round_id, user_id, name, sector_no, turns, turns_at, created_at, acted_at) VALUES (:r, :u, :n, 1, 1, 0, 0, 0)';
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute($insert, ['r' => $this->round, 'u' => $user, 'n' => 'Another']));
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute($insert, ['r' => $this->round, 'u' => $other, 'n' => 'Alpha']));
    }

    // ------------------------------------------------------------------ the JSON API

    /** @param array<string,mixed> $params */
    private function act(int $user, string $action, array $params = []): mixed
    {
        return ($this->game->apiActions()[$action]['run'])($user, $params);
    }

    /** @param array<string,mixed> $query */
    private function list(int $user, string $name, array $query = []): mixed
    {
        return ($this->game->apiLists()[$name])($user, $query);
    }

    public function testEveryActionIsInTheApi(): void
    {
        $this->assertSame(['create_ship', 'move', 'free_flight', 'autopilot', 'local_scan', 'long_range_scan', 'turns_reminder'], array_keys($this->game->apiActions()));
        $this->assertSame(['ship', 'plot', 'explored'], array_keys($this->game->apiLists()));
        $this->assertSame(['name'], $this->game->apiActions()['create_ship']['params']);
        $this->assertSame(['to'], $this->game->apiActions()['move']['params']);
    }

    public function testTheApiRunsTheSameActionsWithTheSameRefusals(): void
    {
        $user = $this->user();
        $state = $this->game->apiState($user);
        $this->assertSame(null, $state['ship']);
        $this->assertSame(60, $state['universe']['sectors']);
        $this->assertTrue($state['open']);
        $this->refused(fn() => $this->act($user, 'move', ['to' => 2]), 'no_ship');
        $this->refused(fn() => $this->list($user, 'ship'), 'no_ship');
        $made = $this->act($user, 'create_ship', ['name' => 'Wayfarer']);
        $this->assertSame('Wayfarer', $made['name']);
        $this->refused(fn() => $this->act($user, 'create_ship', ['name' => 'Again']), 'has_ship');
        $this->assertThrows(\Throwable::class, fn() => $this->act($user, 'create_ship', []));

        $to = $this->web()[1][0];
        $moved = $this->act($user, 'move', ['to' => $to]);
        $this->assertSame([1, $to, 99], [$moved['from'], $moved['to'], $moved['ship']['turns']['held']]);
        $this->assertSame($to, $moved['ship']['sector']['sector']);
        $this->refused(fn() => $this->act($user, 'move', ['to' => $this->away(3)]), 'not_linked');

        $plot = $this->list($user, 'plot', ['to' => 1]);
        $this->assertSame(1, $plot['jumps']);
        $this->assertSame(2, count($this->list($user, 'explored')['explored']));
        $this->assertSame($made['ship_id'], $this->list($user, 'ship')['ship']['ship_id']);
        $target = $this->away(3);
        $jumps = $this->list($user, 'plot', ['to' => $target])['jumps'];
        $this->assertSame($jumps, $this->act($user, 'autopilot', ['to' => $target])['moved'], 'the autopilot flies the course the plotter showed');
        $this->assertSame(1, $this->act($user, 'local_scan', [])['sector']['sector'] > 0 ? 1 : 0);
        $this->assertSame(1, $this->act($user, 'long_range_scan', [])['spent']);
        $this->assertTrue($this->act($user, 'free_flight', ['to' => 1])['spent'] >= 1);
    }

    public function testTheApiSwitchesTheReminder(): void
    {
        $user = $this->user();
        $this->refused(fn() => $this->act($user, 'turns_reminder', ['on' => 1]), 'no_ship');
        $this->act($user, 'create_ship', ['name' => 'Wayfarer']);
        $this->assertTrue($this->act($user, 'turns_reminder', ['on' => 1])['ship']['reminder']);
        $this->assertFalse($this->act($user, 'turns_reminder', ['on' => 0])['ship']['reminder']);
    }

    public function testACaptainOnlyEverReadsTheirOwnShip(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->act($a, 'create_ship', ['name' => 'Alpha']);
        $this->act($b, 'create_ship', ['name' => 'Bravo']);
        $this->act($a, 'move', ['to' => $this->web()[1][0]]);
        $this->assertSame('Bravo', $this->list($b, 'ship')['ship']['name']);
        $this->assertSame(1, $this->list($b, 'ship')['ship']['sector']['sector']);
        $this->assertSame('Bravo', $this->game->apiState($b)['ship']['name']);
        $this->assertSame(1, count($this->list($b, 'explored')['explored']));
    }

    public function testTheApiRefusesWhenNoRoundIsRunning(): void
    {
        $user = $this->user();
        $this->db()->execute('DELETE FROM rounds');
        $this->refused(fn() => $this->act($user, 'create_ship', ['name' => 'Wayfarer']), 'no_round');
        $this->refused(fn() => $this->list($user, 'ship'), 'no_round');
        $state = $this->game->apiState($user);
        $this->assertSame([null, false, null, null], [$state['round'], $state['open'], $state['gsd'], $state['ship']]);
        $this->assertSame(null, $state['universe']);
    }
}
