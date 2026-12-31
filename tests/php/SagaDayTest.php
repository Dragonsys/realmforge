<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Scheduler;
use RealmForge\Saga\CharacterState;
use RealmForge\Saga\DayClock;
use RealmForge\Saga\DayContext;
use RealmForge\Saga\DayReport;
use RealmForge\Saga\RoundOutcome;
use RealmForge\Saga\Rulesets\ConfigSagaRuleset;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

require_once __DIR__ . '/SagaGameCase.php';

/** A game whose daily() fails for the marsh folk and whose round ends once a flag is up, for the tests of what the day service does around a ruleset's hooks. */
final class DayHooksRuleset extends ConfigSagaRuleset
{
    public static bool $over = false;

    public function daily(CharacterState $s, DayContext $ctx): DayReport
    {
        if (($s->choices['folk'] ?? '') === 'marsh') {
            throw new \RuntimeException('the marsh is flooded');
        }
        return parent::daily($s, $ctx);
    }

    public function roundEnd(array $characters): ?RoundOutcome
    {
        return self::$over ? new RoundOutcome(array_key_first($characters), 'goal') : null;
    }
}

/**
 * The new day of a Saga game (docs/SAGA_PLAN.md#turns-and-time): the arithmetic of the game days, then what a day does to each
 * character (budgets and their carry-over, healing, revival, bank interest), several days in one real day, a catch-up after a pause, and
 * the rule that one character's trouble never holds up another's.
 */
final class SagaDayTest extends SagaGameCase
{
    private bool $hooked = false;

    protected function ruleset(array $config): SagaRulesetInterface
    {
        return $this->hooked ? new DayHooksRuleset($config) : new ConfigSagaRuleset($config);
    }

    private function dayBegins(): void
    {
        $this->clock->set(self::at(1, 4, 1));
    }

    // ------------------------------------------------------------------ the arithmetic

    public function testGameDaysFallOnAGridFromTheDaysHour(): void
    {
        $d = new DayClock(4, 24);
        $this->assertSame(1, $d->perDay());
        $this->assertSame(self::at(1, 4), $d->next(self::at(0, 8)));
        $this->assertSame(self::at(1, 4), $d->next(self::at(0, 4)), 'at the moment a day begins the next is a day later');
        $this->assertSame($d->index(self::at(0, 5)), $d->index(self::at(1, 3, 59)), 'a day runs from 04:00 to 03:59');
        $this->assertSame(1, $d->index(self::at(1, 4)) - $d->index(self::at(0, 4)));
        $six = new DayClock(4, 6);
        $this->assertSame(4, $six->perDay());
        $this->assertSame(self::at(0, 10), $six->next(self::at(0, 8)));
        $this->assertSame(4, $six->index(self::at(1, 8)) - $six->index(self::at(0, 8)));
        $this->assertSame(1, $d->number(self::at(0, 9), self::at(0, 8)), 'the round starts on day 1');
        $this->assertSame(3, $d->number(self::at(2, 9), self::at(0, 8)));
        $this->assertSame(1, $d->number(self::at(0, 1), self::at(5, 8)), 'a time before the round is in day 1');
    }

    // ------------------------------------------------------------------ what a day does

    public function testNothingHappensBeforeTheNextDayBegins(): void
    {
        $c = $this->hero();
        $this->assertSame(0, $this->game->days->run());
        $this->clock->set(self::at(1, 3, 59));
        $this->assertSame(0, $this->game->days->run());
        $this->assertSame($c->dayIdx, $this->reload($c)->dayIdx);
    }

    public function testADayRefillsTheBudgetsAndCarriesWhatTheRulesetLetsCarry(): void
    {
        $c = $this->hero();
        $this->game->places->move($c->id, 'thicket');
        $this->set($c, ['budgets' => ['fights' => 2, 'moves' => 15]]);
        $this->dayBegins();
        $this->assertSame(1, $this->game->days->run());
        $after = $this->reload($c)->state;
        $this->assertSame(11, $after->budgets['fights'], 'fights do not carry: a whole new day of them');
        $this->assertSame(35, $after->budgets['moves'], 'moves carry: 15 and the day\'s 20');
        $this->set($c, ['budgets' => ['fights' => 11, 'moves' => 30]]);
        $this->clock->set(self::at(2, 4, 1));
        $this->game->days->run();
        $this->assertSame(40, $this->reload($c)->state->budgets['moves'], 'carry-over stops at the cap of 40');
        $this->set($c, ['budgets' => ['fights' => 11, 'moves' => 45]]);
        $this->clock->set(self::at(3, 4, 1));
        $this->game->days->run();
        $this->assertSame(45, $this->reload($c)->state->budgets['moves'], 'a budget already over the cap is not cut back');
    }

    public function testADayHealsAHalfAndTellsThePlayer(): void
    {
        $c = $this->hero();
        $this->set($c, ['hp' => 10]);
        $this->dayBegins();
        $this->game->days->run();
        $this->assertSame(28, $this->reload($c)->state->hp, 'half of 35 rounded up is 18');
        $day = $this->game->store->lastDay($c->id);
        $this->assertSame(2, $day['day_no'], 'the round began on day 1');
        $this->assertSame([['key' => 'healed', 'params' => ['hp' => 18]]], $day['notes']);
        $this->clock->set(self::at(2, 4, 1));
        $this->game->days->run();
        $this->assertSame(35, $this->reload($c)->state->hp, 'it never goes past the most');
    }

    public function testTheFallenAreRaisedAndWalkedBackToTheStart(): void
    {
        $c = $this->hero();
        $this->game->characters->defeat($c->id);
        $this->assertSame('shrine', $this->reload($c)->state->place);
        $this->dayBegins();
        $this->game->days->run();
        $after = $this->reload($c)->state;
        $this->assertTrue($after->alive);
        $this->assertSame(35, $after->hp);
        $this->assertSame('camp', $after->place, 'the shrine is for the dead alone');
        $this->assertSame('revived', $this->game->store->lastDay($c->id)['notes'][0]['key']);
    }

    public function testTheLivingStayWhereTheyAre(): void
    {
        $c = $this->hero();
        $this->game->places->move($c->id, 'thicket');
        $this->dayBegins();
        $this->game->days->run();
        $this->assertSame('thicket', $this->reload($c)->state->place, 'a new day does not send the living home');
    }

    public function testTheBankPaysInterestUnlessTooManyFightsWereLeftUnspent(): void
    {
        $lazy = $this->hero('Lazy');
        $keen = $this->hero('Keen');
        $this->set($lazy, ['bank' => 1000, 'budgets' => ['fights' => 11, 'moves' => 20]]);
        $this->set($keen, ['bank' => 1000, 'budgets' => ['fights' => 3, 'moves' => 20]]);
        $this->dayBegins();
        $this->game->days->run();
        $this->assertSame(1000, $this->reload($lazy)->state->bank, 'more than six fights left: no interest');
        $this->assertSame(1010, $this->reload($keen)->state->bank, 'one percent from the fixed dice');
        $this->assertSame(['key' => 'interest', 'params' => ['rate' => 1, 'amount' => 10]], $this->game->store->lastDay($keen->id)['notes'][0]);
        $this->assertSame($this->game->ruleset->score($this->reload($keen)->state), $this->reload($keen)->score, 'the score follows the bank');
    }

    // ------------------------------------------------------------------ the time

    public function testADayLastingAFewHoursGivesSeveralDaysInOneRealDay(): void
    {
        $this->start(['day' => ['hour' => 4, 'length_hours' => 6, 'heal_percent' => 50, 'revive' => true]]);
        $c = $this->hero();
        $this->set($c, ['budgets' => ['fights' => 11, 'moves' => 0]]);
        $this->clock->set(self::at(0, 8) + 24 * 3600);
        $this->assertSame(4, $this->game->days->run(), 'four six-hour days make a real one');
        $this->assertSame(40, $this->reload($c)->state->budgets['moves'], 'each of the four days carried and counted: 0, 20, 40, 40');
        $this->assertSame(5, $this->game->store->lastDay($c->id)['day_no']);
        $this->assertSame(0, $this->game->days->run(), 'and no more until the next begins');
    }

    public function testACharacterBehindAfterAPauseIsGivenEveryDayItMissed(): void
    {
        $c = $this->hero();
        $this->set($c, ['budgets' => ['fights' => 0, 'moves' => 0]]);
        $this->clock->set(self::at(3, 9));
        $this->assertSame(3, $this->game->days->run());
        $this->assertSame(4, $this->game->store->lastDay($c->id)['day_no']);
        $this->assertSame(40, $this->reload($c)->state->budgets['moves'], 'three days of twenty, capped at forty');
        $this->assertSame(0, $this->game->days->run(), 'running twice changes nothing');
    }

    public function testACharacterMadeLateOwesNothingForTheDaysBeforeIt(): void
    {
        $this->clock->set(self::at(2, 9));
        $c = $this->hero();
        $this->assertSame(0, $this->game->days->run());
        $this->assertSame(0, $this->game->days->catchUp($c->id), 'nothing is owed');
        $this->clock->set(self::at(3, 4, 5));
        $this->assertSame(1, $this->game->days->run());
    }

    public function testAnEndedRoundGivesNoMoreDays(): void
    {
        $c = $this->hero();
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :r", ['r' => $this->round]);
        $this->dayBegins();
        $this->assertSame(0, $this->game->days->run());
        $this->assertSame($c->dayIdx, $this->reload($c)->dayIdx);
    }

    // ------------------------------------------------------------------ the task and its transactions

    public function testTheSchedulerRunsTheDaysAndSaysHowMany(): void
    {
        $this->hero();
        $this->hero('Second');
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertTrue(in_array('saga_days', $scheduler->taskNames(), true));
        $this->dayBegins();
        $out = $scheduler->forceRun('saga_days');
        $this->assertSame('success', $out['status'], json_encode($out) ?: '');
        $this->assertContains('gave 2 new day(s)', json_encode($out) ?: '');
    }

    public function testOneCharactersFailureLeavesItsOwnDayOwedAndHoldsUpNoOne(): void
    {
        $this->hooked = true;
        $this->start();
        $good = $this->hero('Good', 'fighter', 'hills');
        $bad = $this->hero('Bad', 'scout', 'marsh');
        $this->set($good, ['hp' => 10]);
        $this->set($bad, ['hp' => 10]);
        $this->dayBegins();
        $e = $this->assertThrows(\RuntimeException::class, fn() => $this->game->days->run());
        $this->assertSame('the marsh is flooded', $e->getMessage());
        $this->assertSame(28, $this->reload($good)->state->hp, 'the other character had its day');
        $this->assertSame($good->dayIdx + 1, $this->reload($good)->dayIdx);
        $this->assertSame(10, $this->reload($bad)->state->hp, 'the failed one is just as it was');
        $this->assertSame($bad->dayIdx, $this->reload($bad)->dayIdx, 'and still owes the day');
        $this->assertTrue($this->game->store->lastDay($bad->id) === null, 'its day left no notes behind');
    }

    public function testTheModulesAreToldWhenEveryoneIsUpToDate(): void
    {
        $c = $this->hero();
        $heard = [];
        $this->game->hooks->add('round.daily', function (array $event) use (&$heard): void {
            $heard[] = $event;
        });
        $this->dayBegins();
        $this->game->days->run();
        $this->assertSame([['round_id' => $this->round, 'day' => 2, 'empires' => [$c->id]]], $heard);
    }

    public function testTheRulesetCanEndTheRoundAfterADay(): void
    {
        $this->hooked = true;
        $this->start();
        $c = $this->hero();
        $this->dayBegins();
        DayHooksRuleset::$over = false;
        $this->game->days->run();
        $this->assertFalse($this->game->rounds->closed($this->round));
        DayHooksRuleset::$over = true;
        try {
            $this->clock->set(self::at(2, 4, 1));
            $this->game->days->run();
        } finally {
            DayHooksRuleset::$over = false;
        }
        $this->assertTrue($this->game->rounds->closed($this->round));
        $this->assertSame('goal', $this->game->rounds->endReason($this->round));
        $this->assertSame($c->id, $this->game->rounds->details($this->round)['winner_id']);
    }
}
