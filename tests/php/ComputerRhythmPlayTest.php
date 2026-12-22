<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\ComputerSchedule;
use RealmForge\Core\ComputerSettings;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The daily rhythm of computer players (#227), against a real database: the day's plan is rolled at a wake, stored in the player's row
 * and used all day, a day change rolls the next, a restart or a new game object sees the same plan, a player without a plan gets one,
 * a day off sleeps, the timed task wakes each due player at its own second within a capped budget, a session marks the account as last
 * seen as a person's visit does, and the new settings are checked. T0 is 2027-01-15 08:00 UTC.
 */
final class ComputerRhythmPlayTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;
    private const DAY = 86400;
    private const CALM = '{"drift_hours":0,"length_percent":0,"session_drift":0,"day_off_percent":0,"extra_percent":0}';

    private Clock $clock;
    private Game $game;

    public function setUp(): void
    {
        foreach (['DELETE FROM rounds', 'DELETE FROM users', 'DELETE FROM scheduler_tasks', "DELETE FROM settings WHERE name LIKE 'computer%'"] as $sql) {
            $this->db()->execute($sql);
        }
        $this->clock = new Clock(self::T0);
        $this->start(7);
    }

    private function start(int $seed): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock, new SeededRandom($seed));
        $this->game->rounds->start('Round 1', 30);
    }

    /** @param array<string,int> $over the rhythm settings; the rest is held still */
    private function rhythm(array $over = []): void
    {
        $json = json_encode($over + (array)json_decode(self::CALM, true));
        $this->db()->execute("INSERT INTO settings (name, value, updated_at) VALUES ('computer', :v, 0) ON DUPLICATE KEY UPDATE value = :v2", ['v' => $json, 'v2' => $json]);
    }

    /** A manual computer player in UTC with a usual window of 06:00 to 18:00 and three sessions, with no protection left. */
    private function player(): int
    {
        $id = $this->game->computers->add('builder', 'normal', true);
        $round = $this->game->rounds->current();
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $this->game->store->forPlayer($round['round_id'], $id)->id]);
        $this->db()->execute('UPDATE computer_players SET timezone = :tz, play_start = 6, play_hours = 12, sessions = 3, next_wake_at = :t WHERE user_id = :id',
            ['tz' => 'UTC', 't' => self::T0 - 10, 'id' => $id]);
        return $id;
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        return $this->db()->fetchOne('SELECT * FROM computer_players WHERE user_id = :id', ['id' => $id]) ?? [];
    }

    // ------------------------------------------------------------------ the stored plan

    public function testTheDaysPlanIsRolledAtAWakeStoredAndUsedAllDay(): void
    {
        $this->rhythm(['drift_hours' => 2, 'length_percent' => 40, 'session_drift' => 2]);
        $id = $this->player();
        $this->assertSame(null, $this->row($id)['plan_date'], 'no plan before the first wake');
        $this->assertSame(null, $this->game->computers->rows()[0]['plan']);
        $this->game->computers->wake($id, true);
        $row = $this->row($id);
        $this->assertSame((int)gmdate('Ymd', self::T0), (int)$row['plan_date'], 'a plan for the local day');
        $this->assertTrue((int)$row['plan_start'] >= self::T0 - 8 * self::HOUR && (int)$row['plan_start'] <= self::T0 - 4 * self::HOUR + 30 * 60, 'it opens within two hours of 06:00');
        $this->assertTrue((int)$row['plan_end'] - (int)$row['plan_start'] >= 7.2 * self::HOUR && (int)$row['plan_end'] - (int)$row['plan_start'] <= 16.8 * self::HOUR);
        $this->assertTrue((int)$row['plan_sessions'] >= 1 && (int)$row['plan_sessions'] <= 5);
        $stored = array_intersect_key($row, array_flip(['plan_date', 'plan_start', 'plan_end', 'plan_sessions', 'plan_off', 'plan_extra']));
        // the same plan all day, whatever the dice say
        foreach ([1, 2, 3] as $h) {
            $this->clock->set(self::T0 + $h * self::HOUR);
            $this->game->computers->wake($id, true);
            $this->assertSame($stored, array_intersect_key($this->row($id), $stored), "hour $h: the plan is reused");
        }
        $this->assertTrue($this->row($id)['next_wake_at'] !== null && (int)$this->row($id)['next_wake_at'] > $this->clock->now());
        // a new day, a new plan
        $this->clock->set(self::T0 + 3 * self::DAY + 2 * self::HOUR);
        $this->game->computers->wake($id, true);
        $next = $this->row($id);
        $this->assertTrue((int)$next['plan_date'] > (int)$row['plan_date'], 'the next day\'s plan: ' . $next['plan_date']);
        $this->assertTrue((int)$next['plan_date'] >= (int)gmdate('Ymd', self::T0 + 3 * self::DAY));
    }

    public function testTheShownPlanSurvivesARestartAndIsTheSameForEveryRunner(): void
    {
        $this->rhythm(['drift_hours' => 2]);
        $id = $this->player();
        $this->game->computers->wake($id, true);
        $before = $this->row($id);
        $shown = $this->game->computers->rows()[0]['plan'];
        $this->assertTrue($shown !== null);
        $this->assertSame((int)$before['plan_start'], $shown['start']);
        // a new game object (a restart, the worker's own process, a different seed) reads the stored plan, and keeps it
        $this->game = new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock, new SeededRandom(99));
        $this->assertSame($shown, $this->game->computers->rows()[0]['plan']);
        $this->clock->advance(1800);
        $this->game->computers->wake($id, true);
        $after = $this->row($id);
        foreach (['plan_date', 'plan_start', 'plan_end', 'plan_sessions', 'plan_off', 'plan_extra'] as $column) {
            $this->assertSame($before[$column], $after[$column], "$column is as it was");
        }
    }

    public function testAnExistingPlayerWithoutAPlanGetsOneAtItsNextWake(): void
    {
        $this->rhythm();
        $id = $this->player();
        $this->game->computers->wake($id, true);
        $this->db()->execute('UPDATE computer_players SET plan_date = NULL, plan_start = NULL, plan_end = NULL, plan_sessions = NULL, plan_done = 0,
            plan_off = 0, plan_extra = NULL WHERE user_id = :id', ['id' => $id]);
        $this->assertSame(null, $this->game->computers->rows()[0]['plan']);
        $this->assertSame(null, $this->game->computers->wake($id)['skipped'], 'awake in its usual hours (held still)');
        $this->assertTrue($this->row($id)['plan_date'] !== null, 'a plan was rolled');
    }

    public function testASessionInTheWindowCountsAndTheSessionsLeftShareTheTurns(): void
    {
        $this->rhythm();
        $id = $this->player();
        $this->clock->set(self::T0);   // 08:00, inside 06:00 to 18:00
        $this->assertSame(null, $this->game->computers->wake($id)['skipped']);
        $this->assertSame(1, (int)$this->row($id)['plan_done']);
        $this->game->computers->wake($id, true);
        $this->assertSame(1, (int)$this->row($id)['plan_done'], 'the admin\'s Wake now is no part of the plan');
        $this->assertTrue((int)$this->row($id)['next_wake_at'] > self::T0);
    }

    public function testADayOffSleepsAndTheNextDayIsPlannedAfterIt(): void
    {
        $this->rhythm(['day_off_percent' => 100]);
        $id = $this->player();
        $this->assertSame('asleep', $this->game->computers->wake($id)['skipped'], 'it plays nothing on a day off, though 08:00 is in its usual hours');
        $row = $this->row($id);
        $this->assertSame(1, (int)$row['plan_off'], 'the plan kept is a day off');
        $this->assertSame(0, (int)$row['wakes'], 'no session was played');
        $midnight = (int)$row['plan_end'];
        $this->assertTrue((int)$row['next_wake_at'] > $midnight && (int)$row['next_wake_at'] <= $midnight + self::HOUR, 'it looks again just after the midnight that ends the day');
        $shown = $this->game->computers->rows()[0]['plan'];
        $this->assertTrue($shown !== null && $shown['off']);
        $this->assertContains('a day off', ComputerSchedule::describe($shown, 'UTC'));
        // the day after is an ordinary one again
        $this->rhythm();
        $this->clock->set((int)$row['next_wake_at']);
        $this->assertSame('asleep', $this->game->computers->wake($id)['skipped'], 'it is the small hours');
        $after = $this->row($id);
        $this->assertSame(0, (int)$after['plan_off']);
        $this->assertSame((int)gmdate('Ymd', $midnight), (int)$after['plan_date']);
        $this->assertTrue((int)$after['next_wake_at'] >= (int)$after['plan_start'] && (int)$after['next_wake_at'] < (int)$after['plan_end'], 'its next wake is in the new window');
    }

    // ------------------------------------------------------------------ the scheduler run

    public function testTheTimedTaskWakesEachDuePlayerAtItsOwnSecondWithinTheCap(): void
    {
        $this->rhythm();
        $ids = [$this->player(), $this->player(), $this->player(), $this->player(), $this->player()];
        $due = [self::T0 + 6, self::T0 + 25, self::T0 - 30, self::T0 - 4000, self::T0 + 300];   // the last is beyond the run's reach
        foreach ($ids as $i => $id) {
            $this->db()->execute('UPDATE computer_players SET next_wake_at = :t WHERE user_id = :id', ['t' => $due[$i], 'id' => $id]);
        }
        $slept = [];
        $sleep = function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
            $this->clock->advance((int)ceil($seconds));
        };
        $this->assertContains('woke 4 player(s)', $this->game->computers->run($sleep));
        $this->assertSame(0, (int)$this->row($ids[4])['wakes'], 'a player due in five minutes waits for another run');
        $this->assertTrue($slept !== [] && array_sum($slept) <= ComputerPlayers::SPREAD_SECONDS, 'the pauses stay within the cap: ' . json_encode($slept));
        foreach ($slept as $s) {
            $this->assertTrue($s >= 0 && $s <= ComputerPlayers::SPREAD_SECONDS, "a pause of $s seconds");
        }
        $at = [];
        foreach (array_slice($ids, 0, 4) as $id) {
            $at[$id] = (int)$this->row($id)['last_wake_at'];
        }
        $this->assertTrue(abs($at[$ids[0]] - (self::T0 + 6)) <= 4 && abs($at[$ids[1]] - (self::T0 + 25)) <= 4, 'the ones due soon woke at their own seconds: '
            . ($at[$ids[0]] - self::T0) . ', ' . ($at[$ids[1]] - self::T0));
        $this->assertTrue(count(array_unique($at)) >= 3, 'and the four do not share one second: ' . json_encode(array_map(static fn(int $t): int => $t - self::T0, $at)));
        $this->assertTrue(max($at) - self::T0 <= ComputerPlayers::SPREAD_SECONDS + 1, 'all within the run\'s budget');
    }

    public function testWithoutAPauseTheTaskWakesOnlyWhatIsDueNowAndNobodyWaits(): void
    {
        $this->rhythm();
        $a = $this->player();
        $b = $this->player();
        $this->db()->execute('UPDATE computer_players SET next_wake_at = :t WHERE user_id = :id', ['t' => self::T0 + 20, 'id' => $b]);
        $this->assertContains('woke 1 player(s)', $this->game->computers->run());
        $this->assertSame(1, (int)$this->row($a)['wakes']);
        $this->assertSame(0, (int)$this->row($b)['wakes']);
    }

    public function testThePauseBudgetIsTheSameHoweverManyPlayersAreDue(): void
    {
        $this->rhythm();
        $this->game->computers->settings()->save(['target' => '0', 'batch' => '12', 'max_actions' => '5', 'mix_builder' => '1', 'mix_raider' => '1',
            'mix_trader' => '1', 'mix_turtle' => '1', 'difficulties_easy' => '1', 'difficulties_normal' => '1', 'difficulties_hard' => '1']);
        for ($i = 0; $i < 12; $i++) {
            $this->player();
        }
        $this->db()->execute('UPDATE computer_players SET next_wake_at = :t', ['t' => self::T0 - 100]);
        $total = 0.0;
        $count = 0;
        $sleep = function (float $seconds) use (&$total, &$count): void {
            $total += $seconds;
            $count++;
            $this->clock->advance((int)ceil($seconds));
        };
        $this->assertContains('woke 12 player(s)', $this->game->computers->run($sleep));
        $this->assertTrue($total <= ComputerPlayers::SPREAD_SECONDS, "the pauses of twelve overdue players come to $total seconds");
        $this->assertTrue($count >= 4, 'and they were spread over several moments: ' . $count);
        $seconds = array_column($this->db()->fetchAll('SELECT last_wake_at FROM computer_players'), 'last_wake_at');
        $this->assertTrue(count(array_unique($seconds)) >= 5, 'twelve players, at least five different seconds');
    }

    public function testTheTaskTopsTheRoundUpAboutEveryTenMinutesNotEveryRun(): void
    {
        $this->rhythm();
        $this->game->computers->settings()->save(['target' => '2', 'batch' => '5', 'max_actions' => '40', 'mix_builder' => '1', 'mix_raider' => '1',
            'mix_trader' => '1', 'mix_turtle' => '1', 'difficulties_easy' => '1', 'difficulties_normal' => '1', 'difficulties_hard' => '1']);
        $this->assertContains('founded 2', $this->game->computers->run());
        $this->db()->execute("UPDATE computer_players SET retired_at = 1, next_wake_at = NULL");
        $this->game->computers->settings()->markFilled(null);
        $this->clock->advance(60);
        $this->assertContains('founded 0', $this->game->computers->run(), 'a minute later it does not look again');
        $this->clock->advance(600);
        $this->assertContains('founded 2', $this->game->computers->run(), 'ten minutes later it does');
    }

    // ------------------------------------------------------------------ seen like a person

    public function testAComputerPlayersSessionMarksItLastSeenAsAPersonsVisitDoes(): void
    {
        $this->rhythm();
        $id = $this->player();
        $this->assertSame(null, $this->db()->fetchValue('SELECT last_login FROM users WHERE user_id = :id', ['id' => $id]), 'a new account was never here');
        // asleep: no visit
        $this->clock->set(self::T0 + 14 * self::HOUR);   // 22:00, outside 06:00 to 18:00
        $this->assertSame('asleep', $this->game->computers->wake($id)['skipped']);
        $this->assertSame(null, $this->db()->fetchValue('SELECT last_login FROM users WHERE user_id = :id', ['id' => $id]), 'a sleeping player was not seen');
        $this->assertSame(null, $this->row($id)['last_wake_at'], 'and has not woken');
        // awake: the account was seen now, and the empire shows the turns it spent
        $this->clock->set(self::T0 + 3 * self::DAY + self::HOUR * 2);   // 10:00 three days on
        $r = $this->game->computers->wake($id);
        $this->assertSame(null, $r['skipped']);
        $this->assertSame($this->clock->now(), (int)$this->db()->fetchValue('SELECT last_login FROM users WHERE user_id = :id', ['id' => $id]), 'last seen is now');
        $round = $this->game->rounds->current();
        $empire = $this->game->store->forPlayer($round['round_id'], $id);
        $this->assertTrue($empire->lastTurnAt === $this->clock->now(), 'the empire\'s last turn is stamped as a person\'s');
        $this->assertSame($this->clock->now(), $this->game->defeat->lastSeen($empire), 'and the idle sweep sees a player that was here just now');
    }

    // ------------------------------------------------------------------ the settings

    public function testTheRhythmSettingsHaveDefaultsAreCheckedAndKept(): void
    {
        $this->db()->execute("DELETE FROM settings WHERE name LIKE 'computer%'");
        $s = $this->game->computers->settings();
        $this->assertSame(['drift_hours' => 2, 'length_percent' => 40, 'session_drift' => 2, 'day_off_percent' => 14, 'extra_percent' => 20],
            array_intersect_key($s->get(), ComputerSettings::RHYTHM), 'the defaults: two hours, 40 per cent, two sessions, one day in seven, one in five');
        $form = ['target' => '0', 'batch' => '5', 'max_actions' => '40', 'mix_builder' => '1', 'mix_raider' => '1', 'mix_trader' => '1', 'mix_turtle' => '1',
            'difficulties_easy' => '1', 'difficulties_normal' => '1', 'difficulties_hard' => '1'];
        $bad = $s->save($form + ['drift_hours' => '7', 'length_percent' => '81', 'session_drift' => '-1', 'day_off_percent' => '51', 'extra_percent' => 'many']);
        $this->assertSame(['drift_hours', 'length_percent', 'session_drift', 'day_off_percent', 'extra_percent'], array_keys($bad), 'each is checked against its range');
        $this->assertSame(2, $s->get()['drift_hours'], 'and nothing was stored');
        $this->assertSame([], $s->save($form + ['drift_hours' => '0', 'length_percent' => '80', 'session_drift' => '4', 'day_off_percent' => '50', 'extra_percent' => '100']));
        $this->assertSame(['drift_hours' => 0, 'length_percent' => 80, 'session_drift' => 4, 'day_off_percent' => 50, 'extra_percent' => 100],
            array_intersect_key($s->get(), ComputerSettings::RHYTHM), 'the edges are allowed');
        // a form without them leaves them as they are
        $this->assertSame([], $s->save($form));
        $this->assertSame(80, $s->get()['length_percent']);
        // stored values outside the ranges fall back to the defaults
        $this->db()->execute("UPDATE settings SET value = '{\"drift_hours\":99,\"day_off_percent\":\"x\"}' WHERE name = 'computer'");
        $fresh = (new ComputerSettings($this->db(), $this->clock, static::$config))->get();
        $this->assertSame([2, 14], [$fresh['drift_hours'], $fresh['day_off_percent']]);
    }
}
