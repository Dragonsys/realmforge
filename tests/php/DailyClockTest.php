<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\GameSchedule;
use RealmForge\Engine\DayClock;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * The daily clock (pace.clock, docs/ENGINE_PLAN.md 0.4.0 part 1) and the turns an empire would lose being played for
 * it (#141), against a real database. The made-up `clock` ruleset (tests/rulesets/clock.php) is 540 minutes a day,
 * refilled at 05:00 UTC, nothing kept, no tick when a turn is spent. The tests of the refill itself and of #141 run
 * on copies of the `test` ruleset (24 turns a day, a bank of 100, auto-play: farm while food is below 300, otherwise
 * tax) with a clock added.
 *
 * T0 is 08:00 UTC, three hours after the 05:00 refill.
 */
final class DailyClockTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 86400;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
    }

    // ------------------------------------------------------------------ rulesets

    /** @return array<string,mixed> the made-up clock ruleset */
    private static function clockConfig(): array
    {
        return require __DIR__ . '/../rulesets/clock.php';
    }

    /**
     * The test ruleset with a clock that keeps turns (24 a day up to 100), refilled at 05:00 UTC.
     * @param array<string,mixed> $clock changes to the clock section
     * @return array<string,mixed>
     */
    private static function banked(array $clock = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['pace']['clock'] = $clock + ['refill_hour' => 5];
        return $c;
    }

    /** @return array<string,mixed> the test ruleset with a clock that keeps nothing, 24 a day, refilled at midnight */
    private static function unbanked(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['pace'] = ['turns_per_day' => 24, 'max_turns' => 24, 'start_turns' => 24, 'protection_turns' => 0,
            'clock' => ['bank' => false]];
        return $c;
    }

    /** @param array<string,mixed> $config */
    private function play(array $config): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player = 'alice'): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    private function setTurns(Empire $e, int $turns): void
    {
        $this->db()->execute('UPDATE empires SET turns = :t WHERE empire_id = :id', ['t' => $turns, 'id' => $e->id]);
    }

    private function clockDay(Empire $e): int
    {
        return (int)$this->db()->fetchValue('SELECT clock_day FROM empires WHERE empire_id = :id', ['id' => $e->id]);
    }

    /** @return list<string> the empire's own news events, oldest first */
    private function events(Empire $e): array
    {
        return array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
    }

    // ------------------------------------------------------------------ the arithmetic

    public function testTheDayStartsAtTheRefillHour(): void
    {
        $clock = new DayClock(540, 540, 5);
        $five = intdiv(self::T0, self::DAY) * self::DAY + 5 * 3600;
        $this->assertSame(intdiv(self::T0, self::DAY), $clock->day($five), 'from 05:00 on, the day has its number');
        $this->assertSame(intdiv(self::T0, self::DAY) - 1, $clock->day($five - 1), 'one second before it, the day before');
        $this->assertSame($five + self::DAY, $clock->nextRefill($five));
        $this->assertSame($five + self::DAY, $clock->nextRefill($five + 3600));
        $this->assertSame($five, $clock->nextRefill($five - 1));
        $this->assertSame(self::T0 + 21 * 3600, $clock->nextRefill(self::T0), '08:00 -> 05:00 tomorrow');
        $this->assertSame(intdiv(self::T0, self::DAY), DayClock::utcDay(self::T0));
        $this->assertSame(5, (new DayClock(24, 100))->catchUpDays(), 'five days of 24 fill a bank of 100');
        $this->assertSame(1, (new DayClock(24, 24))->catchUpDays());
    }

    public function testTheStatusCountsTheStoryTimeFromTheTurnsUsed(): void
    {
        $clock = new DayClock(540, 540, 5, false, false, 'minutes', 1020);
        $status = $clock->status(440, self::T0);
        $this->assertSame(['unit' => 'minutes', 'left' => 440, 'per_day' => 540, 'resets_at' => self::T0 + 21 * 3600,
            'shows_at' => 1120], $status, '17:00 and the 100 minutes used');
        $this->assertSame(1020, $clock->status(540, self::T0)['shows_at']);
        $this->assertSame(120, $clock->status(0, self::T0)['shows_at'], 'wraps past midnight: 17:00 and 540 minutes is 02:00');
        $this->assertNull((new DayClock(540, 540, 5, true, true, 'minutes'))->status(10, self::T0)['shows_at']);
    }

    public function testTheUnitsAreFormattedForPeople(): void
    {
        $this->assertSame('1 turn', DayClock::format('turns', 1));
        $this->assertSame('3 turns', DayClock::format('turns', 3));
        $this->assertSame('45 min', DayClock::format('minutes', 45));
        $this->assertSame('3 h', DayClock::format('minutes', 180));
        $this->assertSame('2 h 5 min', DayClock::format('minutes', 125));
        $this->assertSame('2 turns', DayClock::formatRange('turns', 2, 2));
        $this->assertSame('1-3 turns', DayClock::formatRange('turns', 1, 3));
        $this->assertSame('30 min - 1 h', DayClock::formatRange('minutes', 30, 60));
        $this->assertSame('7:35 PM', DayClock::storyTime(19 * 60 + 35));
        $this->assertSame('12:00 AM', DayClock::storyTime(0));
        $this->assertSame('12:30 PM', DayClock::storyTime(12 * 60 + 30));
        $this->assertSame('2:00 AM', DayClock::storyTime(26 * 60), 'past midnight wraps');
    }

    public function testOnlyADailyTurnsRulesetWithAClockHasOne(): void
    {
        $this->assertTrue(DayClock::of(new ConfigRuleset(self::clockConfig())) !== null);
        $this->assertNull(DayClock::of(new ConfigRuleset(require __DIR__ . '/../rulesets/test.php')), 'no pace.clock');
        $clock = DayClock::of(new ConfigRuleset(self::clockConfig()));
        $this->assertTrue($clock !== null && !$clock->bank && !$clock->tick && $clock->unit === 'minutes'
            && $clock->refillHour === 5 && $clock->showsFrom === 1020 && $clock->perDay === 540);
        $defaults = DayClock::of(new ConfigRuleset(self::banked()));
        $this->assertTrue($defaults !== null && $defaults->bank && $defaults->tick && $defaults->unit === 'turns'
            && $defaults->showsFrom === null);
    }

    // ------------------------------------------------------------------ the schema

    public function testTheClockRulesetsAreValid(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::clockConfig()));
        $this->assertSame([], (new RulesetSchema())->validate(self::banked()));
        $this->assertSame([], (new RulesetSchema())->validate(self::unbanked()));
        $this->assertSame([], (new RulesetSchema())->validate(self::banked(['refill_hour' => 23, 'unit' => 'minutes',
            'shows_from' => 0])));
    }

    // ------------------------------------------------------------------ the task and the refill

    public function testAClockGameSchedulesTheClockInsteadOfTheTurnsTask(): void
    {
        $this->play(self::clockConfig());
        $tasks = GameSchedule::build($this->db(), static::$config, $this->game)->taskNames();
        $this->assertTrue(in_array('clock', $tasks, true));
        $this->assertFalse(in_array('turns', $tasks, true));
        $this->assertSame(1440, $this->game->turns->accrualMinutes());
        $this->assertSame(0, $this->game->turns->accrue(5), 'nothing accrues by the hour with a clock');

        $this->play(require __DIR__ . '/../rulesets/test.php');
        $tasks = GameSchedule::build($this->db(), static::$config, $this->game)->taskNames();
        $this->assertTrue(in_array('turns', $tasks, true));
        $this->assertFalse(in_array('clock', $tasks, true));
    }

    public function testTheRefillComesOnceADayHoweverOftenItRuns(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $this->assertSame(540, $e->turns);
        $day = $this->clockDay($e);
        $this->assertSame($this->game->turns->dayClock?->day(self::T0), $day, 'founded with today\'s day');

        $this->setTurns($e, 100);
        $this->assertSame(0, $this->game->turns->refill(), 'the day it was founded');
        $this->clock->advance(20 * 3600);
        $this->assertSame(0, $this->game->turns->refill(), '04:00, an hour before the refill');
        $this->assertSame(100, $this->reload($e)->turns);

        $this->clock->advance(3600);
        $this->assertSame(1, $this->game->turns->refill(), '05:00');
        $this->assertSame(540, $this->reload($e)->turns, 'what was left is gone, today\'s are whole');
        $this->assertSame($day + 1, $this->clockDay($e));
        $this->assertSame(0, $this->game->turns->refill(), 'the same minute again');
        $this->setTurns($e, 7);
        $this->clock->advance(3 * 3600);
        $this->assertSame(0, $this->game->turns->refill(), '08:00, the same day');
        $this->assertSame(7, $this->reload($e)->turns);
    }

    public function testAMissedDayIsNotMadeUpWhenNothingIsKept(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $this->setTurns($e, 0);
        $this->clock->advance(4 * self::DAY);
        $this->assertSame(1, $this->game->turns->refill());
        $this->assertSame(540, $this->reload($e)->turns, 'one day\'s worth however long cron was down');
        $this->assertSame(0, $this->game->turns->refill());
    }

    public function testAKeptBankGainsADayForEachDayMissedUpToTheCap(): void
    {
        $this->play(self::banked());
        $e = $this->newEmpire();
        $this->setTurns($e, 10);
        $this->clock->advance(21 * 3600);
        $this->assertSame(1, $this->game->turns->refill());
        $this->assertSame(34, $this->reload($e)->turns, '10 and the day\'s 24');

        $this->setTurns($e, 0);
        $this->clock->advance(2 * self::DAY);
        $this->assertSame(1, $this->game->turns->refill());
        $this->assertSame(48, $this->reload($e)->turns, 'two days missed, two days of turns');

        $this->clock->advance(10 * self::DAY);
        $this->assertSame(1, $this->game->turns->refill());
        $this->assertSame(100, $this->reload($e)->turns, 'up to max_turns');
        $this->assertSame(0, $this->game->turns->refill());
    }

    public function testAnEmpireFoundedAfterTheRefillGetsNoSecondOne(): void
    {
        $this->play(self::clockConfig());
        $old = $this->newEmpire('alice');
        $this->clock->advance(21 * 3600);
        $young = $this->newEmpire('bob');
        $this->setTurns($old, 100);
        $this->setTurns($young, 100);
        $this->assertSame(1, $this->game->turns->refill(), 'only the one founded yesterday');
        $this->assertSame(540, $this->reload($old)->turns);
        $this->assertSame(100, $this->reload($young)->turns, 'founded today with today\'s turns');
    }

    public function testTheClockOnlyRefillsTheActiveRoundsOfItsRuleset(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $this->setTurns($e, 5);
        $this->clock->advance(31 * self::DAY);
        $this->assertSame(0, $this->game->turns->refill(), 'the round is over');
        $this->assertSame(5, $this->reload($e)->turns);
    }

    public function testTheSchedulerRunsTheClockTask(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $this->setTurns($e, 3);
        $this->clock->advance(21 * 3600);
        $outcome = GameSchedule::build($this->db(), static::$config, $this->game)->forceRun('clock');
        $this->assertSame('success', $outcome['status'] ?? null, json_encode($outcome) ?: '');
        $this->assertSame(540, $this->reload($e)->turns);
    }

    // ------------------------------------------------------------------ tick false

    public function testWithoutATickSpendingATurnIsRefused(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $this->assertFalse($this->game->turns->ticks());
        $this->refusal('not_ticking', fn() => $this->game->turns->spend($e->id, null, 1));
        $this->refusal('not_ticking', fn() => $this->game->turns->spend($e->id, 'farm', 1));
        $api = (new EmpireApi($this->game))->actions();
        $this->refusal('not_ticking', fn() => ($api['turns']['run'])($e->userId, ['action' => '', 'times' => 1]));
        $this->assertSame(540, $this->reload($e)->turns);
    }

    public function testPayingTurnsWithoutATickLeavesTheEconomyAlone(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $before = $e->state;
        $this->game->empires->change($e->id, fn(Empire $x) => $this->game->turns->pay($x, 100));
        $after = $this->reload($e);
        $this->assertSame(440, $after->turns);
        $this->assertSame(120, $after->turnsUsed, 'the 20 it was marked with and 100 more');
        $this->assertSame($before->resources, $after->state->resources, 'no economy tick');
        $this->assertSame($before->population, $after->state->population);

        $this->play(self::banked());
        $e = $this->newEmpire();
        $before = $e->state;
        $this->game->empires->change($e->id, fn(Empire $x) => $this->game->turns->pay($x, 3));
        $this->assertTrue($this->reload($e)->state->resources !== $before->resources, 'with a tick, three ticks ran');
    }

    // ------------------------------------------------------------------ range costs

    public function testARangeCostIsRolledWithinItsBoundsAndBothEndsCanCome(): void
    {
        $this->play(self::clockConfig());
        $turns = $this->game->turns;
        $this->assertSame(45, $turns->roll(45));
        $this->dice->queue(0.0, 61.0, 30.5);
        $this->assertSame(60, $turns->roll([60, 120]));
        $this->assertSame(120, $turns->roll([60, 120]), 'the high end is reachable');
        $this->assertSame(90, $turns->roll([60, 120]));
        $this->assertSame(7, $turns->roll([7, 7]));
    }

    public function testAnAttackChargesARolledCostAndReportsIt(): void
    {
        $this->play(self::clockConfig());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->dice->queue(0.0);
        $charged = null;
        $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10], $charged);
        $this->assertSame(60, $charged, 'the lowest roll of 60-120');
        $this->assertSame(480, $this->reload($a)->turns);

        $api = (new EmpireApi($this->game))->actions();
        $answer = ($api['attack']['run'])($a->userId, ['target' => $d->id, 'type' => 'skirmish', 'units' => ['soldier' => 1]]);
        $this->assertSame(90, $answer['turns'], 'a type with no cost of its own pays the combat default');
        $this->assertSame(390, $this->reload($a)->turns);
    }

    public function testAnOpChargesARolledCostAndReportsIt(): void
    {
        $this->play(self::clockConfig());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        foreach ([$a, $d] as $x) {
            $this->db()->execute("INSERT INTO empire_units (empire_id, item_key, amount) VALUES (:e, 'spy', 5)
                ON DUPLICATE KEY UPDATE amount = 5", ['e' => $x->id]);
        }
        $this->dice->queue(5.0);
        $charged = null;
        $this->game->ops->cast($a->id, 'scout', $d->id, $charged);
        $this->assertTrue($charged !== null && $charged >= 10 && $charged <= 30, "charged $charged");
        $this->assertSame(540 - $charged, $this->reload($a)->turns);
        $answer = (new EmpireApi($this->game))->actions()['cast']['run']($a->userId, ['op' => 'pilfer', 'target' => $d->id]);
        $this->assertSame(45, $answer['turns'], 'a fixed cost is reported too');
    }

    public function testAClaimOfMoreTurnsThanAreLeftIsRefused(): void
    {
        $this->play(self::clockConfig());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->setTurns($a, 30);
        $this->refusal('no_turns', fn() => $this->game->combat->attack($a->id, $d->id, 'skirmish', ['soldier' => 1]));
        $this->assertSame(30, $this->reload($a)->turns);
    }

    // ------------------------------------------------------------------ the display

    public function testTheApiShowsTheClock(): void
    {
        $this->play(self::clockConfig());
        $e = $this->newEmpire();
        $this->setTurns($e, 440);
        $api = new EmpireApi($this->game);
        $this->assertSame(['unit' => 'minutes', 'left' => 440, 'per_day' => 540, 'resets_at' => self::T0 + 21 * 3600,
            'shows_at' => 1120], $api->state($e->userId)['empire']['clock']);

        $this->play(require __DIR__ . '/../rulesets/test.php');
        $e = $this->newEmpire();
        $this->assertNull((new EmpireApi($this->game))->state($e->userId)['empire']['clock'], 'no clock, no field');
    }

    public function testTheTurnWarningAppliesOnlyWhenTurnsAreKept(): void
    {
        $this->play(self::clockConfig());
        $this->assertFalse($this->game->turnsWarning->applies(), 'nothing is stored, so nothing to warn about');
        $e = $this->newEmpire();
        $this->assertNull($this->game->turnsWarning->status($e->turns));
        $this->assertSame(0, $this->game->turnsWarning->remind());

        $this->play(self::banked());
        $this->assertTrue($this->game->turnsWarning->applies());
        $e = $this->newEmpire();
        $this->setTurns($e, 99);
        $status = $this->game->turnsWarning->status(99);
        $this->assertTrue($status !== null && $status['near'], 'near the cap');
        $this->assertSame(self::T0 + 21 * 3600 - self::T0, (int)$this->game->turns->refillIn(), 'the next refill is the next hand-out');
    }

    // ------------------------------------------------------------------ #141: turns that would be lost are played

    public function testTurnsOverTheCapArePlayedForTheEmpireWhenTheyAccrue(): void
    {
        $this->play(require __DIR__ . '/../rulesets/test.php');
        $e = $this->newEmpire();
        $this->setTurns($e, 98);
        $before = $this->reload($e);
        $this->assertSame(1, $this->game->turns->accrue(24));
        $after = $this->reload($e);
        $this->assertSame(100, $after->turns, '22 played, then the 24 arrive, up to the cap');
        $this->assertSame($before->turnsUsed + 22, $after->turnsUsed, 'they count as used');
        $this->assertSame($before->lastTurnAt, $after->lastTurnAt, 'but are no visit');
        $this->assertTrue($after->state->resources !== $before->state->resources, 'each was a tick');
        $this->assertContains('turns_auto', implode(',', $this->events($e)));
    }

    public function testNothingIsPlayedWhileTheTurnsStillFit(): void
    {
        $this->play(require __DIR__ . '/../rulesets/test.php');
        $e = $this->newEmpire();
        $this->setTurns($e, 70);
        $before = $this->reload($e);
        $this->game->turns->accrue(24);
        $after = $this->reload($e);
        $this->assertSame(94, $after->turns);
        $this->assertSame($before->turnsUsed, $after->turnsUsed);
        $this->assertSame($before->state->resources, $after->state->resources);
        $this->assertNotContains('turns_auto', implode(',', $this->events($e)));
    }

    public function testNothingIsPlayedWhenTheRulesetHasNoAutoAction(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        unset($c['autoplay']);
        $this->play($c);
        $this->assertFalse($this->game->ruleset->hasAutoplay());
        $e = $this->newEmpire();
        $this->setTurns($e, 98);
        $before = $this->reload($e);
        $this->game->turns->accrue(24);
        $after = $this->reload($e);
        $this->assertSame(100, $after->turns, 'lost as before');
        $this->assertSame($before->turnsUsed, $after->turnsUsed);
        $this->assertSame($before->state->resources, $after->state->resources);
        $this->assertNotContains('turns_auto', implode(',', $this->events($e)));
    }

    public function testTheTurnsLeftAtTheRefillWhenNothingIsKeptArePlayed(): void
    {
        $this->play(self::unbanked());
        $this->assertTrue($this->game->ruleset->hasAutoplay());
        $e = $this->newEmpire();
        $this->setTurns($e, 10);
        $before = $this->reload($e);
        $this->clock->advance(self::DAY);
        $this->assertSame(1, $this->game->turns->refill());
        $after = $this->reload($e);
        $this->assertSame(24, $after->turns, 'a whole new day');
        $this->assertSame($before->turnsUsed + 10, $after->turnsUsed, 'the 10 left were played');
        $this->assertTrue($after->state->resources !== $before->state->resources);
        $this->assertContains('turns_auto', implode(',', $this->events($e)));
    }

    public function testAKeptBankPlaysOnlyWhatTheRefillWouldPushOverTheCap(): void
    {
        $this->play(self::banked());
        $e = $this->newEmpire();
        $this->setTurns($e, 95);
        $before = $this->reload($e);
        $this->clock->advance(21 * 3600);
        $this->assertSame(1, $this->game->turns->refill());
        $after = $this->reload($e);
        $this->assertSame(100, $after->turns, '19 played, 76 left, 24 more');
        $this->assertSame($before->turnsUsed + 19, $after->turnsUsed);

        $this->setTurns($e, 50);
        $used = $this->reload($e)->turnsUsed;
        $this->clock->advance(self::DAY);
        $this->game->turns->refill();
        $this->assertSame(74, $this->reload($e)->turns, 'room for the whole day: nothing is played');
        $this->assertSame($used, $this->reload($e)->turnsUsed);
    }
}
