<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\GameSchedule;
use RealmForge\Core\Scheduler;
use RealmForge\Engine\CalendarService;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TickReport;
use RealmForge\Engine\TurnService;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The ContinuousWithActions and WorldCalendar turn models and orders that travel, against a real database. Each model
 * runs on a copy of the `test` ruleset (tests/rulesets/test.php) with another turn model and pace:
 *
 * - `flow` (ContinuousWithActions): an economy tick every 10 minutes, each a sixth of a turn (turn_minutes 60);
 *   24 action turns a day, banked up to 10; a new empire has 5.
 * - `days` (WorldCalendar): a 2-hour in-game day with one action, planned up to 3 days ahead; auto-play farms
 *   while food is below 300, otherwise taxes.
 *
 * The test ruleset's expedition takes soldiers away for an hour, costs 2 turns, loses a tenth of them and claims half
 * an acre of plains for each soldier sent. A new empire has 10 soldiers, 50 plains and 500 food.
 */
final class TurnModelsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    // ------------------------------------------------------------------ rulesets

    /** @return array<string,mixed> the test ruleset as the `flow` (ContinuousWithActions) game */
    private static function flow(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['key'] = 'flow';
        $c['turn_model'] = 'ContinuousWithActions';
        $c['pace'] = ['tick_minutes' => 10, 'turn_minutes' => 60, 'action_turns_per_day' => 24, 'max_action_turns' => 10,
            'start_action_turns' => 5, 'protection_hours' => 0];
        return $c;
    }

    /** @return array<string,mixed> the test ruleset as the `days` (WorldCalendar) game */
    private static function days(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['key'] = 'days';
        $c['turn_model'] = 'WorldCalendar';
        $c['pace'] = ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0];
        return $c;
    }

    private function play(ConfigRuleset $ruleset): void
    {
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player = 'alice'): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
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

    /** @return list<string> the empire's own news events, oldest first */
    private function events(Empire $e): array
    {
        return array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
    }

    /** The state after $n ticks of $action at $scale, worked out by the ruleset directly. */
    private function ticked(EmpireState $state, int $n, ?string $action, float $scale): EmpireState
    {
        for ($i = 0; $i < $n; $i++) {
            $state = $this->game->ruleset->tick($state, new TickContext($action, $scale, false, self::T0))->state;
        }
        return $state;
    }

    /** Two states hold the same things (an item at 0 may be stored or left out). */
    private function assertSameState(EmpireState $expected, EmpireState $actual, string $msg = ''): void
    {
        $norm = static function (EmpireState $s): array {
            $v = get_object_vars($s);
            foreach ($v as &$part) {
                if (is_array($part)) {
                    $part = array_filter($part, static fn(mixed $x): bool => $x !== 0 && $x !== 0.0);
                    ksort($part);
                }
            }
            return $v;
        };
        $this->assertSame($norm($expected), $norm($actual), $msg);
    }

    // ------------------------------------------------------------------ ContinuousWithActions

    public function testAContinuousEmpireStartsWithActionTurnsAndItsTickClock(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $this->assertSame(5, $e->turns);
        $this->assertSame(self::T0, $e->tickedAt);
        $this->assertNull($e->worldDay);
        $this->assertSame(60, $this->game->turns->accrualMinutes(), 'one action turn an hour');
        $this->refusal('not_daily', fn() => $this->game->turns->spend($e->id, 'farm', 1));
    }

    public function testTheEconomyTicksEachDueEmpireOnceForEachWholeTick(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $this->assertSame(0, $this->game->turns->economy(), 'nothing is due yet');

        $this->clock->advance(25 * 60);
        $this->assertSame(1, $this->game->turns->economy());
        $after = $this->reload($e);
        $this->assertSame(self::T0 + 20 * 60, $after->tickedAt, 'two ticks; the odd 5 minutes wait');
        $this->assertSameState($this->ticked($e->state, 2, null, 1 / 6), $after->state, 'each tick is a sixth of a turn');

        $this->assertSame(0, $this->game->turns->economy(), 'a second run in the same minute changes nothing');
        $this->assertSameState($after->state, $this->reload($e)->state);
    }

    public function testTheEconomyCatchesUpInSteps(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $this->clock->advance(200 * 600);
        $this->game->turns->economy();
        $this->assertSame(self::T0 + TurnService::MAX_CATCH_UP * 600, $this->reload($e)->tickedAt);
        $this->game->turns->economy();
        $this->assertSame(self::T0 + 200 * 600, $this->reload($e)->tickedAt, 'the rest on the next run');
    }

    public function testTheEconomyStopsAtTheRoundsEnd(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $this->clock->advance(40 * 86400);
        for ($i = 0; $i < 40; $i++) {
            $this->game->turns->economy();
        }
        $this->assertSame(self::T0 + 30 * 86400, $this->reload($e)->tickedAt);
    }

    public function testTheEconomyBatchesEmpiresOldestFirst(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $a = $this->newEmpire('alice');
        $this->clock->advance(600);
        $b = $this->newEmpire('bob');
        $this->clock->advance(600);
        $this->assertSame(1, $this->game->turns->economy(1));
        $this->assertSame(self::T0 + 1200, $this->reload($a)->tickedAt);
        $this->assertSame(self::T0 + 600, $this->reload($b)->tickedAt, 'bob waits for the next run');
        $this->assertSame(1, $this->game->turns->economy(1));
        $this->assertSame(self::T0 + 1200, $this->reload($b)->tickedAt);
    }

    public function testAFailedTickRollsBackThatEmpireOnly(): void
    {
        // A ruleset whose tick fails for empires taxing at 0%.
        $ruleset = new class(self::flow()) extends ConfigRuleset {
            public function tick(EmpireState $state, TickContext $context): TickReport
            {
                if ($state->taxRate === 0) {
                    throw new \RuntimeException('broken tick');
                }
                return parent::tick($state, $context);
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $a = $this->game->empires->setTaxRate($a->id, 0);
        $this->clock->advance(600);
        $err = $this->assertThrows(\RuntimeException::class, fn() => $this->game->turns->economy());
        $this->assertTrue(str_contains($err->getMessage(), 'ticked 1'), $err->getMessage());
        $this->assertSame(self::T0, $this->reload($a)->tickedAt, 'alice is rolled back');
        $this->assertSameState($a->state, $this->reload($a)->state);
        $this->assertSame(self::T0 + 600, $this->reload($b)->tickedAt, 'bob is ticked');
    }

    public function testActionTurnsAccrueUpToTheirCap(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $this->assertSame(1, $this->game->turns->accrue(3));
        $this->assertSame(8, $this->reload($e)->turns);
        $this->game->turns->accrue(5);
        $this->assertSame(10, $this->reload($e)->turns, 'max_action_turns');
    }

    public function testTheContinuousGameSchedulesItsTasks(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $tasks = GameSchedule::build($this->db(), static::$config, $this->game)->taskNames();
        foreach (['turns', 'economy', 'orders', 'land_market'] as $task) {
            $this->assertTrue(in_array($task, $tasks, true), "schedules $task");
        }
        $this->assertFalse(in_array('world_day', $tasks, true));
    }

    // ------------------------------------------------------------------ orders

    public function testAnOrderTakesItsUnitsAwayUntilItArrives(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $sent = $this->game->orders->send($e->id, 'expedition', ['soldier' => 10]);
        $this->assertSame(0, $sent->state->units['soldier'], 'the soldiers left');
        $this->assertSame(3, $sent->turns, 'two action turns');
        $out = $this->game->orders->outgoing($e->id);
        $this->assertSame(1, count($out));
        $this->assertSame(['soldier' => 10], $out[0]['units']);
        $this->assertSame(self::T0 + 3600, $out[0]['arrives_at']);

        $this->clock->advance(3599);
        $this->assertSame(0, $this->game->orders->resolve(), 'still on the way');
        $this->clock->advance(1);
        $this->assertSame(1, $this->game->orders->resolve());
        $back = $this->reload($e);
        $this->assertSame(9, $back->state->units['soldier'], 'a tenth lost');
        $this->assertSame(55, $back->state->land['plains'], 'half an acre for each soldier sent');
        $this->assertSame([], $this->game->orders->outgoing($e->id));
        $this->assertSame(0, $this->game->orders->resolve(), 'resolved once');
        $this->assertSame(['order_sent', 'order_back'], array_values(array_intersect($this->events($e), ['order_sent', 'order_back'])));
    }

    public function testAnOrderIsRefusedWhenItCannotGo(): void
    {
        $this->play(new ConfigRuleset(self::flow()));
        $e = $this->newEmpire();
        $this->refusal('unknown', fn() => $this->game->orders->send($e->id, 'invasion', ['soldier' => 1]));
        $this->refusal('wrong_unit', fn() => $this->game->orders->send($e->id, 'expedition', ['spy' => 1]));
        $this->refusal('bad_count', fn() => $this->game->orders->send($e->id, 'expedition', ['soldier' => -1]));
        $this->refusal('no_units', fn() => $this->game->orders->send($e->id, 'expedition', []));
        $this->refusal('too_few', fn() => $this->game->orders->send($e->id, 'expedition', ['soldier' => 11]));
        $this->game->orders->send($e->id, 'expedition', ['soldier' => 1]);
        $this->game->orders->send($e->id, 'expedition', ['soldier' => 1]);
        $this->refusal('no_turns', fn() => $this->game->orders->send($e->id, 'expedition', ['soldier' => 1]));
        $this->assertSame(8, $this->reload($e)->state->units['soldier'], 'refused orders take nothing');
    }

    public function testDailyTurnsPayForOrdersWithTurns(): void
    {
        $this->play(EmpireFamily::ruleset('test'));
        $e = $this->newEmpire();
        $this->assertSame(48, $this->game->orders->send($e->id, 'expedition', ['soldier' => 4])->turns);
    }

    // ------------------------------------------------------------------ WorldCalendar

    public function testCalendarDaysCountFromTheRoundsStart(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $this->assertSame(0, CalendarService::dayNumber(self::T0, self::T0, 7200));
        $this->assertSame(0, CalendarService::dayNumber(self::T0, self::T0 + 7199, 7200));
        $this->assertSame(1, CalendarService::dayNumber(self::T0, self::T0 + 7200, 7200));
        $this->assertSame(-1, CalendarService::dayNumber(self::T0, self::T0 - 1, 7200));
        $e = $this->newEmpire();
        $this->assertSame(-1, $e->worldDay, 'day 0 is the first day for an empire founded at the start');
        $this->assertSame(0, $e->turns, 'no turns in a calendar game');
        $this->clock->advance(5 * 7200 + 60);
        $this->assertSame(4, $this->newEmpire('bob')->worldDay, 'a late empire starts with the current day');
    }

    public function testAFinishedDayIsAutoPlayedOnce(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $e = $this->newEmpire();
        $this->assertSame(0, $this->game->calendar->advance(), 'day 0 is still going');
        $this->clock->advance(7200);
        $this->assertSame(1, $this->game->calendar->advance());
        $after = $this->reload($e);
        $this->assertSame(0, $after->worldDay);
        $this->assertSameState($this->ticked($e->state, 1, 'tax', 1.0), $after->state, 'food is not short, so it taxes');
        $this->assertSame(0, $this->game->calendar->advance(), 'applied once');
        $this->assertTrue(in_array('days', $this->events($e), true));
    }

    public function testAPlannedActionThatCostsTooMuchIsAPlainDay(): void
    {
        $c = self::days();
        $c['actions']['feast'] = ['turns' => 1, 'cost' => ['gold' => 5000], 'boost' => ['growth' => 2]];
        $c['actions']['tax']['cost'] = ['gold' => 10];
        $this->play(new ConfigRuleset($c));
        $e = $this->newEmpire();
        $this->game->calendar->plan($e->id, 0, 0, 'feast');
        $this->clock->advance(7200);
        $this->game->calendar->advance();
        $after = $this->reload($e);
        $paid = static fn(EmpireState $s, int $gold): EmpireState => $s->with(['resources' => ['gold' => $s->resource('gold') - $gold] + $s->resources]);
        $this->assertSameState($this->ticked($paid($e->state, 10), 1, 'tax', 1.0), $after->state,
            'not the feast: the auto-played tax, which pays its 10 gold');
        $this->assertTrue(in_array('plan_failed', $this->events($e), true));

        $this->db()->execute("UPDATE empire_resources SET amount = 5 WHERE item_key = 'gold'");
        $broke = $this->reload($e)->state;
        $this->clock->advance(7200);
        $this->game->calendar->advance();
        $this->assertSameState($this->ticked($broke, 1, null, 1.0), $this->reload($e)->state, 'too poor to tax: a plain day');
    }

    public function testAutoPlayFarmsWhileFoodIsShort(): void
    {
        $ruleset = new ConfigRuleset(self::days());
        $state = $ruleset->newEmpire(['race' => 'human']);
        $this->assertSame('tax', $ruleset->autoAction($state));
        $this->assertSame('farm', $ruleset->autoAction($state->with(['resources' => ['food' => 299] + $state->resources])));
        $plain = self::days();
        unset($plain['autoplay']);
        $this->assertNull((new ConfigRuleset($plain))->autoAction($state), 'no rules: a plain tick');
    }

    public function testMissedDaysAreCaughtUp(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $e = $this->newEmpire();
        $this->clock->advance(40 * 7200);
        $this->game->calendar->advance();
        $this->assertSame(CalendarService::MAX_DAYS - 1, $this->reload($e)->worldDay);
        $this->game->calendar->advance();
        $this->assertSame(39, $this->reload($e)->worldDay);
        $this->assertSame(40, $this->reload($e)->turnsUsed, 'one action a day');
    }

    public function testAPlannedActionReplacesAutoPlay(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $e = $this->newEmpire();
        $this->assertSame(0, $this->game->calendar->plan($e->id, 0, 0, 'farm'));
        $this->assertSame([['day' => 0, 'slot' => 0, 'action' => 'farm', 'units' => [], 'target' => null, 'count' => 0,
            'gives' => [], 'wants' => [], 'terms' => [], 'part_of' => null]], $this->game->calendar->plans($e->id));
        $this->clock->advance(7200);
        $this->game->calendar->advance();
        $this->assertSameState($this->ticked($e->state, 1, 'farm', 1.0), $this->reload($e)->state);
        $this->assertSame([], $this->game->calendar->plans($e->id), 'used plans are gone');
    }

    public function testAPlanForAnAppliedDayGoesToTheNextOpenDay(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $e = $this->newEmpire();
        $this->clock->advance(7200);
        $this->game->calendar->advance();
        $this->assertSame(1, $this->game->calendar->plan($e->id, 0, 0, 'farm'), 'day 0 is done');
        $this->assertSame(3, $this->game->calendar->plan($e->id, 3, 0, 'tax'), 'three days ahead: 1, 2 and 3');
        $this->refusal('too_far', fn() => $this->game->calendar->plan($e->id, 4, 0, 'tax'));
        $this->refusal('bad_slot', fn() => $this->game->calendar->plan($e->id, 1, 1, 'tax'));
        $this->refusal('unknown', fn() => $this->game->calendar->plan($e->id, 1, 0, 'dance'));
        $this->game->calendar->cancel($e->id, 3, 0);
        $this->assertSame(1, count($this->game->calendar->plans($e->id)));
    }

    public function testAPlannedOrderLeavesAtTheEndOfItsDay(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $e = $this->newEmpire();
        $this->refusal('plan_orders', fn() => $this->game->orders->send($e->id, 'expedition', ['soldier' => 10]));
        $this->game->calendar->plan($e->id, 0, 0, 'expedition', ['soldier' => 10]);
        $this->game->calendar->plan($e->id, 1, 0, 'expedition', ['soldier' => 10]);
        $this->clock->advance(2 * 7200);
        $this->game->calendar->advance();
        $after = $this->reload($e);
        $this->assertSame(1, $after->worldDay);
        $this->assertSame(0, $after->state->units['soldier'] ?? 0);
        $out = $this->game->orders->outgoing($e->id);
        $this->assertSame(1, count($out), 'day 1 had no soldiers left to send');
        $this->assertSame(self::T0 + 7200 + 3600, $out[0]['arrives_at'], 'left at the end of day 0');
        $this->assertTrue(in_array('plan_failed', $this->events($e), true));
        $this->assertSame(1, $this->game->orders->resolve());
        $this->assertSame(9, $this->reload($e)->state->units['soldier']);
    }

    public function testTheCalendarGameSchedulesItsTasks(): void
    {
        $this->play(new ConfigRuleset(self::days()));
        $tasks = GameSchedule::build($this->db(), static::$config, $this->game)->taskNames();
        $this->assertTrue(in_array('world_day', $tasks, true));
        $this->assertTrue(in_array('orders', $tasks, true));
        $this->assertFalse(in_array('turns', $tasks, true), 'no turns to hand out');
        $this->assertFalse(in_array('economy', $tasks, true));
        $this->refusal('not_calendar', fn() => (new Game($this->db(), EmpireFamily::ruleset('test'), static::$config,
            $this->clock))->calendar->plan(1, 0, 0, 'farm'));
    }

    // ------------------------------------------------------------------ the scheduler's own-transaction tasks

    public function testATaskWithItsOwnTransactionsRunsOutsideTheClocksTransaction(): void
    {
        $db = $this->db();
        $scheduler = new Scheduler($db);
        $inside = [];
        $scheduler->register('batch', function () use ($db, &$inside): string {
            $inside[] = $db->inTransaction();
            return 'done';
        }, 1, true);
        $scheduler->register('plain', function () use ($db, &$inside): string {
            $inside[] = $db->inTransaction();
            return 'done';
        }, 1);
        $this->assertSame('success', $scheduler->forceRun('batch')['status']);
        $this->assertSame('success', $scheduler->forceRun('plain')['status']);
        $this->assertSame([false, true], $inside);
    }

    public function testAFailingOwnTransactionTaskStillMovesItsClock(): void
    {
        $scheduler = new Scheduler($this->db());
        $scheduler->register('batch', fn() => throw new \RuntimeException('half done'), 1, true);
        $outcome = $scheduler->forceRun('batch');
        $this->assertSame('error', $outcome['status']);
        $this->assertSame('half done', $outcome['error']);
        $this->assertTrue($scheduler->status()['batch']['last_run'] !== null, 'the clock moved; the task keeps its own progress');
        $this->assertSame('error', $scheduler->recentLog(1)[0]['status']);
    }
}
