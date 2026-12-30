<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Orders\TurnClock;

/**
 * The turn deadlines of the Orders family (docs/ORDERS_PLAN.md#turns-and-the-deadline), with the time fixed: where the first and the
 * next deadline fall, that a server that was down does not owe a burst of turns, that an admin's moved deadline returns to the fixed
 * hour, and when orders close.
 */
final class TurnClockTest extends TestCase
{
    /** A midnight UTC, a whole number of days after the epoch. */
    private const DAY = 1_798_156_800;

    private static function at(int $day, int $hour, int $minute = 0): int
    {
        return self::DAY + $day * 86400 + $hour * 3600 + $minute * 60;
    }

    public function testTheFirstDeadlineIsTheFirstFixedHourAfterTheFirstWindow(): void
    {
        $clock = new TurnClock(20, 24, 12, 0);
        $this->assertSame(self::at(0, 20), $clock->firstDeadline(self::at(0, 8)), '12 hours from 08:00 is exactly 20:00');
        $this->assertSame(self::at(1, 20), $clock->firstDeadline(self::at(0, 8, 1)), 'one minute later it is the next fixed hour');
        $this->assertSame(self::at(1, 20), $clock->firstDeadline(self::at(0, 19)), 'a round that starts at 19:00 gets 25 hours');
        $this->assertSame(self::at(0, 20), $clock->firstDeadline(self::at(0, 3)), 'and one that starts at 03:00 gets 17 hours');
    }

    public function testAnEmptyFirstWindowStillLeavesTimeToWrite(): void
    {
        $clock = new TurnClock(20, 24, 0, 0);
        $this->assertSame(self::at(1, 20), $clock->firstDeadline(self::at(0, 20)), 'started at the fixed hour itself: the next day, not that second');
        $this->assertSame(self::at(0, 20), $clock->firstDeadline(self::at(0, 19, 59)));
    }

    public function testTheNextDeadlineIsOneLengthOnFromTheLast(): void
    {
        $clock = new TurnClock(20, 24, 12, 0);
        $this->assertSame(self::at(2, 20), $clock->nextDeadline(self::at(1, 20), self::at(1, 20, 1)));
        $short = new TurnClock(6, 6, 3, 0);
        $this->assertSame(self::at(0, 12), $short->nextDeadline(self::at(0, 6), self::at(0, 6, 2)), 'turns of six hours fall at 00, 06, 12 and 18');
        $this->assertSame(self::at(0, 18), $short->nextDeadline(self::at(0, 12), self::at(0, 12)));
        $this->assertSame(self::at(1, 0), $short->nextDeadline(self::at(0, 18), self::at(0, 18)));
    }

    public function testADownServerSettlesOneTurnAndNoBurst(): void
    {
        $clock = new TurnClock(20, 24, 12, 0);
        // the server was off for two and a half days after the deadline of day 1
        $now = self::at(3, 9);
        $next = $clock->nextDeadline(self::at(1, 20), $now);
        $this->assertSame(self::at(3, 20), $next, 'the next deadline is the first fixed hour after now, not the one that already passed');
        $this->assertTrue($next > $now, 'and it is in the future');
        // and settled a little late, the next one is still the regular one
        $this->assertSame(self::at(2, 20), $clock->nextDeadline(self::at(1, 20), self::at(1, 20, 3)));
        $this->assertSame(self::at(2, 20), $clock->nextDeadline(self::at(1, 20), self::at(2, 19, 59)), 'even a whole day late, while the regular one is still ahead');
    }

    public function testADeadlineAtTheMomentOfSettlingIsNotRepeated(): void
    {
        $clock = new TurnClock(20, 24, 12, 0);
        $this->assertSame(self::at(3, 20), $clock->nextDeadline(self::at(1, 20), self::at(2, 20)), 'a turn settled exactly at the next fixed hour skips it: that turn would be due at once');
    }

    public function testAMovedDeadlineReturnsToTheFixedHour(): void
    {
        $clock = new TurnClock(20, 24, 12, 0);
        $moved = self::at(1, 14, 30);
        $this->assertSame(self::at(1, 20), $clock->nextDeadline($moved, $moved), 'moved to 14:30, the next is that evening at 20:00');
        $this->assertSame(self::at(2, 20), $clock->nextDeadline(self::at(1, 20, 5), self::at(1, 20, 5)), 'moved to just after 20:00, the next is the day after');
    }

    public function testTheGridHoldsAcrossAMonthAndAFarEpoch(): void
    {
        $clock = new TurnClock(3, 8, 4, 0);
        $deadline = $clock->firstDeadline(self::at(0, 10));
        for ($i = 0; $i < 100; $i++) {
            $this->assertSame(0, ($deadline - 3 * 3600) % (8 * 3600), "deadline $i is on the grid");
            $next = $clock->nextDeadline($deadline, $deadline + 1);
            $this->assertSame($deadline + 8 * 3600, $next);
            $deadline = $next;
        }
        $this->assertSame(0, (new TurnClock(0, 24, 0, 0))->atOrAfter(0), 'the epoch itself is on a midnight grid');
        $this->assertSame(3600, (new TurnClock(1, 24, 0, 0))->atOrAfter(0), 'a time before the first hour of the epoch rounds up');
    }

    public function testOrdersCloseBeforeTheDeadlineByTheLock(): void
    {
        $clock = new TurnClock(20, 24, 12, 300);
        $deadline = self::at(1, 20);
        $this->assertTrue($clock->ordersOpen($deadline, $deadline - 301));
        $this->assertFalse($clock->ordersOpen($deadline, $deadline - 300), 'at exactly the lock the orders are closed');
        $this->assertFalse($clock->ordersOpen($deadline, $deadline + 1));
        $this->assertTrue((new TurnClock(20, 24, 12, 0))->ordersOpen($deadline, $deadline - 1), 'with no lock they stay open to the last second');
        $this->assertFalse((new TurnClock(20, 24, 12, 0))->ordersOpen($deadline, $deadline));
    }

    public function testDueAndSecondsLeft(): void
    {
        $clock = new TurnClock(20, 24, 12, 0);
        $deadline = self::at(1, 20);
        $this->assertFalse($clock->due($deadline, $deadline - 1));
        $this->assertTrue($clock->due($deadline, $deadline));
        $this->assertTrue($clock->due($deadline, $deadline + 99999));
        $this->assertSame(90, $clock->secondsLeft($deadline, $deadline - 90));
        $this->assertSame(0, $clock->secondsLeft($deadline, $deadline + 90), 'never negative');
    }

    public function testTheLengthAndTheDailyFlag(): void
    {
        $this->assertSame(86400, (new TurnClock(20, 24, 12, 0))->length());
        $this->assertTrue((new TurnClock(20, 24, 12, 0))->isDaily());
        $this->assertFalse((new TurnClock(20, 12, 6, 0))->isDaily());
        $built = TurnClock::fromTurns(['hour' => 5, 'length_hours' => 12, 'first_window_hours' => 6, 'lock_seconds' => 60]);
        $this->assertSame(43200, $built->length());
        $this->assertSame(self::at(0, 17), $built->firstDeadline(self::at(0, 0)), 'six hours from midnight is 06:00, so the next of 05:00 and 17:00 is 17:00');
    }
}
