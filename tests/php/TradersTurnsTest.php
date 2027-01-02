<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Traders\AutopilotStops;
use RealmForge\Traders\GalacticDate;
use RealmForge\Traders\Plotter;
use RealmForge\Traders\Ship;
use RealmForge\Traders\Turns;

/**
 * The arithmetic of a Traders ship (docs/TRADERS_PARITY.md rows U-17 to U-22 and U-31), which needs no database: how turns accrue (ticks,
 * the cap, missed ticks, the active window), the warning, what a jump and a flight cost in hundredths of a turn, the galactic date, the
 * course plotter and the autopilot's checks.
 */
final class TradersTurnsTest extends TestCase
{
    private const T0 = 1_800_000_000;

    /** 2 turns every 2 minutes up to 200, for 30 days after the captain was last seen, warned from 90 percent. */
    private function turns(array $changes = []): Turns
    {
        return new Turns($changes + ['per_tick' => 2, 'tick_minutes' => 2, 'cap' => 200, 'active_days' => 30, 'warn_percent' => 90]);
    }

    // ------------------------------------------------------------------ accrual

    public function testATickGivesTurnsAndOnlyWholeTicksCount(): void
    {
        $t = $this->turns();
        $this->assertSame(['turns' => 10, 'at' => self::T0], $t->accrue(10, self::T0, self::T0, self::T0 + 119), 'a minute short of a tick pays nothing');
        $this->assertSame(['turns' => 12, 'at' => self::T0 + 120], $t->accrue(10, self::T0, self::T0, self::T0 + 120));
        $this->assertSame(['turns' => 16, 'at' => self::T0 + 360], $t->accrue(10, self::T0, self::T0, self::T0 + 479), 'three ticks, the fourth not yet');
    }

    public function testMissedTicksArePaidAtOnceWhenTheShipIsNextSeen(): void
    {
        $t = $this->turns();
        // three hours away: 90 ticks of 2 turns, and the clock for the next tick is where the last one ended
        $this->assertSame(['turns' => 190, 'at' => self::T0 + 10800], $t->accrue(10, self::T0, self::T0, self::T0 + 10800 + 30));
        $this->assertSame(['turns' => 190, 'at' => self::T0 + 10800], $t->accrue(10, self::T0, self::T0, self::T0 + 10800 + 30), 'asking twice pays the same');
    }

    public function testTurnsStopAtTheCapAndWhatIsAboveItIsLost(): void
    {
        $t = $this->turns();
        $full = $t->accrue(190, self::T0, self::T0, self::T0 + 86400);
        $this->assertSame(200, $full['turns']);
        $this->assertSame(self::T0 + 86400, $full['at'], 'a full ship has nothing to count towards, so the count starts again now');
        $this->assertSame(200, $t->accrue(200, self::T0, self::T0, self::T0 + 86400)['turns'], 'already full');
        $this->assertSame(250, $t->accrue(250, self::T0, self::T0, self::T0 + 86400)['turns'], 'more than the cap (a lowered cap) is not taken away');
    }

    public function testAShipEarnsOnlyWhileItsCaptainHasBeenSeenInTheActiveDays(): void
    {
        $t = $this->turns(['cap' => 100000]);
        $away = self::T0 + 40 * 86400;
        $got = $t->accrue(0, self::T0, self::T0, $away);
        $this->assertSame(30 * 720 * 2, $got['turns'], '30 days of 720 ticks a day, and not the ten days after');
        $this->assertSame($away, $got['at'], 'a captain who comes back starts counting from the moment it did');
        $this->assertSame(['turns' => 5, 'at' => $away], $t->accrue(5, $away - 100, self::T0, $away), 'nothing is owed past the window, and the count restarts');
    }

    public function testTheClockNeverRunsBackwards(): void
    {
        $this->assertSame(['turns' => 10, 'at' => self::T0 + 500], $this->turns()->accrue(10, self::T0 + 500, self::T0, self::T0));
    }

    public function testTheWarningComesFromNinetyPercentOfTheCap(): void
    {
        $t = $this->turns();
        $this->assertSame(180, $t->warnAt());
        $this->assertFalse($t->status(179, self::T0, self::T0)['near']);
        $near = $t->status(180, self::T0, self::T0);
        $this->assertTrue($near['near']);
        $this->assertFalse($near['full']);
        $this->assertSame(10 * 120, $near['full_in'], '20 turns to go is ten ticks of two minutes');
        $full = $t->status(200, self::T0, self::T0);
        $this->assertTrue($full['full']);
        $this->assertFalse($full['near'], 'a full ship has its own, stronger, note');
        $this->assertSame(0, $full['full_in']);
        $this->assertSame(200, $full['max']);
        $this->assertSame(1, $this->turns(['cap' => 1, 'warn_percent' => 1])->warnAt());
    }

    public function testFullInCountsFromWhereTheNextTickIs(): void
    {
        $t = $this->turns();
        // 3 ticks are needed (5 turns short of full at 2 a tick); one minute of the first has passed
        $this->assertSame(3 * 120 - 60, $t->fullIn(195, self::T0, self::T0 + 60));
        $this->assertSame(0, $t->fullIn(195, self::T0, self::T0 + 10_000), 'never negative');
    }

    // ------------------------------------------------------------------ costs

    public function testAJumpAtTheOrdinaryRateCostsOneWholeTurn(): void
    {
        $this->assertSame(['whole' => 1, 'frac' => 0], Turns::charge(100, 0));
        $this->assertSame(['whole' => 3, 'frac' => 0], Turns::charge(300, 0));
    }

    public function testAFractionOfATurnIsCarriedToTheNextJump(): void
    {
        $this->assertSame(['whole' => 0, 'frac' => 50], Turns::charge(50, 0), 'the first jump of a half-turn ship is free');
        $this->assertSame(['whole' => 1, 'frac' => 0], Turns::charge(50, 50), 'the second pays the turn');
        $this->assertSame(['whole' => 1, 'frac' => 25], Turns::charge(75, 50), 'three quarters on top of half a turn');
        $frac = 0;
        $paid = 0;
        for ($i = 0; $i < 10; $i++) {
            $c = Turns::charge(50, $frac);
            [$paid, $frac] = [$paid + $c['whole'], $c['frac']];
        }
        $this->assertSame(5, $paid, 'ten half-turn jumps cost five turns');
        $this->assertSame(0, $frac);
    }

    public function testAMultiplierIsKeptInHundredths(): void
    {
        $this->assertSame(50, Turns::hundredths(0.5));
        $this->assertSame(100, Turns::hundredths(1));
        $this->assertSame(115, Turns::hundredths('1.15'));
        $this->assertSame(29, Turns::hundredths(0.29), 'no float slip: 0.29 * 100 is 28.999999999999996');
    }

    public function testAFreeFlightCostsTheDistanceOverTheSpeedRoundedUpAndAtLeastOne(): void
    {
        $this->assertSame(1, Turns::flight(0.4, 10, 1), 'never less than a turn');
        $this->assertSame(1, Turns::flight(10.0, 10, 1));
        $this->assertSame(2, Turns::flight(10.1, 10, 1), 'a little over a turn is two');
        $this->assertSame(5, Turns::flight(50.0, 10, 1));
        $this->assertSame(10, Turns::flight(50.0, 10, 2), 'the ruleset\'s cost multiplier');
        $this->assertSame(3, Turns::flight(36.0, 12, 1), 'exactly three is three');
        $this->assertSame(3, Turns::flight(3.6, 1.2, 1), 'and a float that is a hair over still is');
    }

    // ------------------------------------------------------------------ the galactic date

    public function testTheGalacticDateCountsDaysAndHundredthsSinceTheRoundBegan(): void
    {
        $this->assertSame('0.00', GalacticDate::at(self::T0, self::T0)['text']);
        $this->assertSame('0.00', GalacticDate::at(self::T0 + 863, self::T0)['text'], 'a hundredth is 864 seconds, 14.4 minutes');
        $this->assertSame('0.01', GalacticDate::at(self::T0 + 864, self::T0)['text']);
        $this->assertSame('0.99', GalacticDate::at(self::T0 + 86399, self::T0)['text'], 'cut and never rounded: it does not reach 1.00 early');
        $this->assertSame('1.00', GalacticDate::at(self::T0 + 86400, self::T0)['text']);
        $date = GalacticDate::at(self::T0 + 37 * 86400 + 73 * 864, self::T0);
        $this->assertSame(['day' => 37, 'hundredths' => 73, 'text' => '37.73'], $date);
        $this->assertSame('0.00', GalacticDate::at(self::T0 - 500, self::T0)['text'], 'before the start is the start');
    }

    // ------------------------------------------------------------------ the plotter

    /** @return array<int,list<int>> a ring of 1 to 8 with a shortcut from 1 to 5 */
    private static function ring(): array
    {
        $near = [];
        for ($i = 1; $i <= 8; $i++) {
            $next = $i % 8 + 1;
            $near[$i][] = $next;
            $near[$next][] = $i;
        }
        $near[1][] = 5;
        $near[5][] = 1;
        foreach ($near as &$list) {
            sort($list);
        }
        return $near;
    }

    public function testThePlotterFindsTheShortestRoute(): void
    {
        $near = self::ring();
        $this->assertSame([2], Plotter::route($near, 1, 2, 20));
        $this->assertSame([5], Plotter::route($near, 1, 5, 20), 'the shortcut, one jump, not four round the ring');
        $this->assertSame([8, 7], Plotter::route($near, 1, 7, 20), 'round the other way, two jumps');
        $this->assertSame([5, 6], Plotter::route($near, 1, 6, 20));
        $this->assertSame([], Plotter::route($near, 3, 3, 20), 'it is there already');
        $route = Plotter::route($near, 3, 7, 20) ?? [];
        $this->assertSame(4, count($route), 'four jumps, whichever way round the ring');
        $at = 3;
        foreach ($route as $step) {
            $this->assertTrue(in_array($step, $near[$at], true), "$at is linked to $step");
            $at = $step;
        }
        $this->assertSame(7, $at);
        $this->assertSame(Plotter::route($near, 3, 7, 20), Plotter::route($near, 3, 7, 20), 'the same course every time');
    }

    public function testACourseLongerThanTheLimitIsNotPlotted(): void
    {
        $near = [];
        for ($i = 1; $i <= 30; $i++) {
            $near[$i] = array_values(array_filter([$i - 1, $i + 1], static fn(int $n): bool => $n >= 1 && $n <= 30));
        }
        $this->assertSame(range(2, 21), Plotter::route($near, 1, 21, 20), 'twenty jumps is allowed');
        $this->assertNull(Plotter::route($near, 1, 22, 20), 'twenty-one is not');
        $this->assertSame(range(2, 4), Plotter::route($near, 1, 4, 3));
        $this->assertNull(Plotter::route($near, 1, 5, 3));
        $this->assertNull(Plotter::route([1 => [2], 2 => [1], 3 => []], 1, 3, 20), 'no way at all');
    }

    public function testTheSectorsWithinReachAreListedNearestFirst(): void
    {
        $near = self::ring();
        $this->assertSame([['sector' => 2, 'jumps' => 1], ['sector' => 5, 'jumps' => 1], ['sector' => 8, 'jumps' => 1]], Plotter::within($near, 1, 1, 150));
        $two = Plotter::within($near, 1, 2, 150);
        $this->assertSame([2, 5, 8, 3, 4, 6, 7], array_column($two, 'sector'));
        $this->assertSame([1, 1, 1, 2, 2, 2, 2], array_column($two, 'jumps'));
        $this->assertSame([2, 5], array_column(Plotter::within($near, 1, 2, 2), 'sector'), 'at most the limit');
        $this->assertSame([], Plotter::within($near, 1, 0, 150));
    }

    // ------------------------------------------------------------------ the autopilot's checks

    private static function ship(int $turns): Ship
    {
        return new Ship(1, 1, 1, 'Test', 1, $turns, self::T0, 100, 0, 0, 1, false, self::T0, self::T0);
    }

    public function testTheStandardAutopilotStopsWhenTheNextJumpCannotBePaid(): void
    {
        $stops = AutopilotStops::standard();
        $this->assertNull($stops->reason(self::ship(5), 7, 1));
        $this->assertNull($stops->reason(self::ship(1), 7, 1), 'the last turn is enough');
        $this->assertSame('turns', $stops->reason(self::ship(0), 7, 1));
        $this->assertNull($stops->reason(self::ship(0), 7, 0), 'a jump that costs nothing whole (half a turn) goes');
    }

    public function testMoreChecksCanBeAddedAndTheFirstReasonWins(): void
    {
        $stops = AutopilotStops::standard()->with(static fn(Ship $s, int $next, int $whole): ?string => $next === 9 ? 'mines' : null)
            ->with(static fn(Ship $s, int $next, int $whole): ?string => $next >= 9 ? 'customs' : null);
        $this->assertNull($stops->reason(self::ship(5), 8, 1));
        $this->assertSame('mines', $stops->reason(self::ship(5), 9, 1));
        $this->assertSame('customs', $stops->reason(self::ship(5), 10, 1));
        $this->assertSame('turns', $stops->reason(self::ship(0), 9, 1), 'running out of turns is checked first');
        $this->assertNull(AutopilotStops::standard()->reason(self::ship(5), 9, 1), 'the original list is not changed by adding to a copy');
    }
}
