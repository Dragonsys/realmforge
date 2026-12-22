<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ComputerSchedule;
use RealmForge\Core\ComputerSettings;

/**
 * The daily rhythm of computer players (#227; docs/CORE_SPEC.md#computer-players), as arithmetic: the day's plan drifts within the
 * admin's limits, days off and extra sessions come at about the set rates, the extra session keeps out of the dead of the night, the gaps
 * between sessions are wide and skewed, a stored plan is used all day and the next day's is rolled after it, and the wake times of a
 * run are spread within their cap. The clock and the dice are fixed (SeededRandom, T0 is 2027-01-15 08:00 UTC), so nothing here needs
 * a database; the part that stores the plan is ComputerRhythmPlayTest.
 */
final class ComputerRhythmTest extends TestCase
{
    private const T0 = 1_800_000_000;
    private const DAY = 86400;
    private const HOUR = 3600;

    /** @var array{drift_hours:int, length_percent:int, session_drift:int, day_off_percent:int, extra_percent:int} */
    private const DEFAULTS = ['drift_hours' => 2, 'length_percent' => 40, 'session_drift' => 2, 'day_off_percent' => 14, 'extra_percent' => 20];
    /** @var array{drift_hours:int, length_percent:int, session_drift:int, day_off_percent:int, extra_percent:int} */
    private const CALM = ['drift_hours' => 0, 'length_percent' => 0, 'session_drift' => 0, 'day_off_percent' => 0, 'extra_percent' => 0];

    /** @var array{timezone:string, play_start:int, play_hours:int, sessions:int} */
    private const USUAL = ['timezone' => 'UTC', 'play_start' => 10, 'play_hours' => 8, 'sessions' => 4];

    /** The local midnight (UTC here) that starts the day $n days after T0's. */
    private static function day(int $n): int
    {
        return intdiv(self::T0, self::DAY) * self::DAY + $n * self::DAY;
    }

    public function testTheDefaultsAreTheSettingsDefaults(): void
    {
        $this->assertSame(self::DEFAULTS, array_intersect_key(ComputerSettings::DEFAULTS, self::DEFAULTS));
    }

    public function testWithNothingToDriftEveryDayIsTheUsualRhythm(): void
    {
        for ($d = 0; $d < 40; $d++) {
            $plan = ComputerSchedule::rollDay(self::day($d) + 5 * self::HOUR, self::USUAL, self::CALM, new SeededRandom(3 + $d));
            $this->assertSame(['start' => self::day($d) + 10 * self::HOUR, 'end' => self::day($d) + 18 * self::HOUR, 'sessions' => 4, 'done' => 0, 'off' => false,
                'extra' => null], array_intersect_key($plan, array_flip(['start', 'end', 'sessions', 'done', 'off', 'extra'])), "day $d");
        }
    }

    public function testTheWindowAndTheSessionsDriftWithinTheSettingsAndDaysOffAndExtrasComeAtTheirRates(): void
    {
        $random = new SeededRandom(11);
        $starts = [];
        $lengths = [];
        $sessions = [];
        $off = 0;
        $extra = 0;
        $days = 1500;
        for ($d = 0; $d < $days; $d++) {
            $plan = ComputerSchedule::rollDay(self::day($d) + 3 * self::HOUR, self::USUAL, self::DEFAULTS, $random);
            if ($plan['off']) {
                $off++;
                $this->assertSame([0, null], [$plan['sessions'], $plan['extra']], 'a day off has no session');
                continue;
            }
            $starts[] = $plan['start'] - self::day($d);
            $lengths[] = $plan['end'] - $plan['start'];
            $sessions[$plan['sessions']] = ($sessions[$plan['sessions']] ?? 0) + 1;
            $extra += $plan['extra'] === null ? 0 : 1;
        }
        // up to 2 hours either side of 10:00; 8 hours, 40 per cent either side; 4 sessions, up to 2 either side
        $this->assertTrue(min($starts) >= 8 * self::HOUR && max($starts) <= 12 * self::HOUR, 'starts stay within two hours of 10:00');
        $this->assertTrue(min($starts) < 8.5 * self::HOUR && max($starts) > 11.5 * self::HOUR, 'and use the whole range: ' . min($starts) . '..' . max($starts));
        $this->assertTrue(min($lengths) >= 4.8 * self::HOUR && max($lengths) <= 11.2 * self::HOUR, 'lengths stay within 40 per cent of 8 hours');
        $this->assertTrue(min($lengths) < 5.5 * self::HOUR && max($lengths) > 10.5 * self::HOUR, 'and use the whole range');
        $this->assertTrue(min(array_keys($sessions)) === 2 && max(array_keys($sessions)) === 6, 'sessions run from 2 to 6: ' . json_encode($sessions));
        $this->assertTrue(count(array_unique($starts)) > 100, 'the days differ');
        $this->assertTrue($off > $days * 0.10 && $off < $days * 0.18, "about one day in seven is a day off: $off of $days");
        $worked = $days - $off;
        $this->assertTrue($extra > $worked * 0.15 && $extra < $worked * 0.25, "about one working day in five has an extra session: $extra of $worked");
    }

    public function testLimitsAreRespectedAtTheirEdges(): void
    {
        // a window that cannot start before midnight or run longer than the clamp, and at least one session
        $early = ['timezone' => 'UTC', 'play_start' => 0, 'play_hours' => 23, 'sessions' => 1];
        $wide = ['drift_hours' => 6, 'length_percent' => 80, 'session_drift' => 4, 'day_off_percent' => 0, 'extra_percent' => 0];
        $random = new SeededRandom(5);
        for ($d = 0; $d < 300; $d++) {
            $plan = ComputerSchedule::rollDay(self::day($d), $early, $wide, $random);
            $this->assertTrue($plan['start'] >= self::day($d), 'never before midnight');
            $this->assertTrue($plan['end'] - $plan['start'] >= 2 * self::HOUR, 'a window of at least two hours');
            $this->assertTrue($plan['end'] - $plan['start'] <= 23 * self::HOUR, 'and under a day');
            $this->assertTrue($plan['sessions'] >= 1 && $plan['sessions'] <= 8, 'sessions: ' . $plan['sessions']);
        }
    }

    public function testAnExtraSessionKeepsOutOfTheWindowAndTheDeadOfNightUnlessThePlayerIsANightOwl(): void
    {
        $every = ['drift_hours' => 0, 'length_percent' => 0, 'session_drift' => 0, 'day_off_percent' => 0, 'extra_percent' => 100];
        $random = new SeededRandom(21);
        $deadHour = static fn(int $time): bool => (int)gmdate('G', $time) >= 1 && (int)gmdate('G', $time) < 5;
        // a player whose hours stop before the small hours never plays in them
        $lark = ['timezone' => 'UTC', 'play_start' => 23, 'play_hours' => 2, 'sessions' => 2];
        $this->assertFalse(ComputerSchedule::nightOwl($lark), '23:00 to 01:00 stops before the dead of night');
        $this->assertFalse(ComputerSchedule::nightOwl(self::USUAL));
        for ($d = 0; $d < 400; $d++) {
            foreach ([self::USUAL, $lark] as $rhythm) {
                $plan = ComputerSchedule::rollDay(self::day($d), $rhythm, $every, $random);
                $this->assertTrue($plan['extra'] !== null, 'an extra session every day when asked');
                $this->assertFalse($deadHour((int)$plan['extra']), 'not in the dead of the night: ' . gmdate('H:i', (int)$plan['extra']));
                $this->assertTrue($plan['extra'] < $plan['start'] - 1800 || $plan['extra'] >= $plan['end'] + 1800, 'and not in or next to the window');
            }
        }
        // a night owl's hours take in the small hours, and then its extra session may fall in them
        $owl = ['timezone' => 'UTC', 'play_start' => 23, 'play_hours' => 8, 'sessions' => 4];
        $this->assertTrue(ComputerSchedule::nightOwl($owl), '23:00 to 07:00 holds the dead of night');
        $night = 0;
        for ($d = 0; $d < 600; $d++) {
            $plan = ComputerSchedule::rollDay(self::day($d), $owl, $every, $random);
            $night += $deadHour((int)$plan['extra']) ? 1 : 0;
        }
        $this->assertTrue($night > 30, "a night owl sometimes plays in the small hours: $night of 600");
    }

    public function testTheGapsBetweenSessionsAreWideAndSkewed(): void
    {
        $rhythm = ['timezone' => 'UTC', 'play_start' => 8, 'play_hours' => 12, 'sessions' => 6];
        $opts = self::CALM;
        $random = new SeededRandom(9);
        $gaps = [];
        for ($d = 0; $d < 300; $d++) {
            $plan = ComputerSchedule::rollDay(self::day($d), $rhythm, $opts, $random);
            $now = ComputerSchedule::firstWake($plan, $random);
            $played = 0;
            while ($played < 12) {
                $this->assertTrue(ComputerSchedule::awake($plan, $now), 'each session falls inside the window');
                $played++;
                [$plan, $next] = ComputerSchedule::nextWake($now, $plan, $rhythm, $opts, $random);
                if ($plan['date'] !== (int)gmdate('Ymd', self::day($d))) {
                    break;   // the day is over: the next day's plan
                }
                $gaps[] = $next - $now;
                $now = $next;
            }
            $this->assertTrue($played <= 6, "a day never holds more sessions than its plan: $played");
        }
        sort($gaps);
        $this->assertTrue($gaps[0] >= 180, 'the quickest return is minutes, not seconds: ' . $gaps[0]);
        $this->assertTrue($gaps[(int)(count($gaps) * 0.1)] < 25 * 60, 'one gap in ten is a quick return of under 25 minutes');
        $this->assertTrue($gaps[(int)(count($gaps) * 0.9)] > 90 * 60, 'and one in ten is a long gap of over 90 minutes');
        $this->assertTrue($gaps[(int)(count($gaps) / 2)] < $gaps[(int)(count($gaps) * 0.75)], 'with a long tail above the median');
    }

    public function testAStoredPlanIsUsedAllDayAndTheNextDaysIsRolledAfterIt(): void
    {
        $random = new SeededRandom(2);
        $now = self::day(0) + 9 * self::HOUR;
        $plan = ComputerSchedule::plan(null, $now, self::USUAL, self::CALM, $random);
        $this->assertSame((int)gmdate('Ymd', $now), $plan['date']);
        // while it has anything left it is handed back as it is, whatever the dice would say
        foreach ([10, 14, 17] as $h) {
            $this->assertSame($plan, ComputerSchedule::plan($plan, self::day(0) + $h * self::HOUR, self::USUAL, self::DEFAULTS, new SeededRandom($h)));
        }
        // the day is over: the next day's plan
        $later = ComputerSchedule::plan($plan, self::day(0) + 19 * self::HOUR, self::USUAL, self::CALM, $random);
        $this->assertSame((int)gmdate('Ymd', self::day(1)), $later['date']);
        $this->assertSame(self::day(1) + 10 * self::HOUR, $later['start']);
        // after a long outage it is the day that is on
        $back = ComputerSchedule::plan($plan, self::day(9) + 12 * self::HOUR, self::USUAL, self::CALM, $random);
        $this->assertSame((int)gmdate('Ymd', self::day(9)), $back['date']);
        // the last session of a day rolls the next day at once, and the next wake is in it
        $last = ComputerSchedule::nextWake(self::day(0) + 17 * self::HOUR + 1800, ['done' => 3] + $plan, self::USUAL, self::CALM, $random);
        $this->assertSame((int)gmdate('Ymd', self::day(1)), $last[0]['date'], 'the plan for the next day is the one kept');
        $this->assertTrue($last[1] >= $last[0]['start'] && $last[1] < $last[0]['end'], 'and the next wake is in its window');
    }

    public function testPlansFollowOneAnotherADayAtATimeAndNeverOverlap(): void
    {
        $tokyo = ['timezone' => 'Asia/Tokyo', 'play_start' => 21, 'play_hours' => 10, 'sessions' => 4];
        $random = new SeededRandom(31);
        $plan = ComputerSchedule::plan(null, self::T0, $tokyo, self::DEFAULTS, $random);
        $now = self::T0;
        $dates = [];
        for ($i = 0; $i < 400; $i++) {
            [$kept, $next] = ComputerSchedule::nextWake($now, $plan, $tokyo, self::DEFAULTS, $random);
            $this->assertTrue($next > $now, 'time moves on');
            if ($kept['date'] !== $plan['date']) {
                $this->assertTrue($kept['start'] >= $plan['end'] + 1800 || $kept['off'], 'a window opens half an hour after the last closed');
                $dates[] = $kept['date'];
                $this->assertSame(1, (int)round((strtotime((string)$kept['date']) - strtotime((string)$plan['date'])) / self::DAY), 'a day at a time');
            }
            $plan = $kept;
            $now = $next;
        }
        $this->assertTrue(count($dates) > 30, 'many days passed: ' . count($dates));
    }

    public function testADayOffHasNoSessionAndTheNextDayIsRolledAfterItsMidnight(): void
    {
        $off = ['drift_hours' => 2, 'length_percent' => 40, 'session_drift' => 2, 'day_off_percent' => 100, 'extra_percent' => 100];
        $random = new SeededRandom(8);
        $plan = ComputerSchedule::rollDay(self::day(0) + 6 * self::HOUR, self::USUAL, $off, $random);
        $this->assertTrue($plan['off']);
        foreach ([0, 6, 12, 18, 23] as $h) {
            $this->assertFalse(ComputerSchedule::awake($plan, self::day(0) + $h * self::HOUR), "asleep at $h:00");
        }
        $first = ComputerSchedule::firstWake($plan, $random);
        $this->assertTrue($first > self::day(1) && $first <= self::day(1) + self::HOUR, 'it wakes after the midnight that ends the day');
        $this->assertTrue(ComputerSchedule::spent($plan, self::day(1)), 'and the plan is spent by then');
        [$kept] = ComputerSchedule::nextWake(self::day(0) + 7 * self::HOUR, $plan, self::USUAL, $off, $random);
        $this->assertSame((int)gmdate('Ymd', self::day(1)), $kept['date'], 'the day after is rolled at once');
    }

    public function testAnExtraSessionIsAnOpenSpanOfItsOwn(): void
    {
        $plan = ['date' => (int)gmdate('Ymd', self::day(0)), 'start' => self::day(0) + 12 * self::HOUR, 'end' => self::day(0) + 18 * self::HOUR,
            'sessions' => 3, 'done' => 0, 'off' => false, 'extra' => self::day(0) + 7 * self::HOUR];
        $this->assertFalse(ComputerSchedule::awake($plan, self::day(0) + 6 * self::HOUR + 3599));
        $this->assertTrue(ComputerSchedule::awake($plan, self::day(0) + 7 * self::HOUR));
        $this->assertTrue(ComputerSchedule::awake($plan, self::day(0) + 7 * self::HOUR + 1799));
        $this->assertFalse(ComputerSchedule::awake($plan, self::day(0) + 7 * self::HOUR + 1800));
        $this->assertSame(1, ComputerSchedule::sessionsLeft($plan, self::day(0) + 7 * self::HOUR), 'the extra session takes the turns of one');
        $this->assertSame(3, ComputerSchedule::sessionsLeft($plan, self::day(0) + 13 * self::HOUR));
        $this->assertSame(2, ComputerSchedule::sessionsLeft(['done' => 1] + $plan, self::day(0) + 13 * self::HOUR));
        $this->assertTrue(ComputerSchedule::spent($plan, self::day(0) + 20 * self::HOUR), 'both the window and the extra are over');
        $this->assertFalse(ComputerSchedule::spent($plan, self::day(0) + 7 * self::HOUR));
        // the extra session is no part of the window's count; the wake after it goes to the window
        [$kept, $next] = ComputerSchedule::nextWake(self::day(0) + 7 * self::HOUR + 60, $plan, self::USUAL, self::CALM, new SeededRandom(1));
        $this->assertSame(0, $kept['done']);
        $this->assertTrue($next >= $plan['start'] && $next < $plan['end']);
        // a Wake now is no part of the count either
        [$kept] = ComputerSchedule::nextWake(self::day(0) + 13 * self::HOUR, $plan, self::USUAL, self::CALM, new SeededRandom(1), false);
        $this->assertSame(0, $kept['done']);
        [$kept] = ComputerSchedule::nextWake(self::day(0) + 13 * self::HOUR, $plan, self::USUAL, self::CALM, new SeededRandom(1));
        $this->assertSame(1, $kept['done']);
    }

    public function testTheWakesOfARunAreSpreadWithinTheCapAndKeepTheirOwnSeconds(): void
    {
        $now = self::T0;
        $when = ComputerSchedule::spread([1 => $now + 10, 2 => $now + 44, 3 => $now - 4, 4 => $now - 3000, 5 => $now + 400, 6 => $now], $now, 45, new SeededRandom(4));
        $this->assertSame(10.0, $when[1], 'due in ten seconds: wakes in ten');
        $this->assertSame(44.0, $when[2]);
        $this->assertTrue($when[3] >= 0 && $when[3] <= 14, 'a little overdue: a short pause: ' . $when[3]);
        $this->assertTrue($when[4] >= 0 && $when[4] <= 45, 'a long overdue one still waits no longer than the cap: ' . $when[4]);
        $this->assertSame(45.0, $when[5], 'never past the cap');
        $this->assertTrue($when[6] >= 0 && $when[6] <= 10);
        $sorted = array_values($when);
        $copy = $sorted;
        sort($copy);
        $this->assertSame($copy, $sorted, 'earliest first');
        // many overdue players do not share one second
        $many = ComputerSchedule::spread(array_fill(1, 20, $now - 600), $now, 45, new SeededRandom(6));
        $this->assertTrue(count(array_unique(array_map(static fn(float $f): int => (int)$f, $many))) >= 10, 'twenty overdue players land in at least ten different seconds');
        $this->assertTrue(max($many) <= 45.0);
    }

    public function testThePlanIsDescribedInPlainWordsInThePlayersOwnTime(): void
    {
        $tokyo = ['timezone' => 'Asia/Tokyo', 'play_start' => 21, 'play_hours' => 8, 'sessions' => 3];
        $plan = ComputerSchedule::rollDay(self::T0, $tokyo, self::CALM, new SeededRandom(1));
        $this->assertSame('2027-01-15 (Asia/Tokyo): plays from 21:00 to 05:00 (the next morning), up to 3 session(s), 0 played.', ComputerSchedule::describe($plan, 'Asia/Tokyo'));
        $plan['extra'] = $plan['start'] - 14 * self::HOUR;
        $this->assertSame('2027-01-15 (Asia/Tokyo): plays from 21:00 to 05:00 (the next morning), up to 3 session(s), 0 played, and once at 07:00 outside its window.',
            ComputerSchedule::describe($plan, 'Asia/Tokyo'));
        $off = ComputerSchedule::rollDay(self::T0, $tokyo, ['day_off_percent' => 100] + self::CALM, new SeededRandom(1));
        $this->assertSame('2027-01-15 (Asia/Tokyo): a day off, no sessions.', ComputerSchedule::describe($off, 'Asia/Tokyo'));
    }

    public function testAnUnknownTimeZoneIsUtc(): void
    {
        $plan = ComputerSchedule::rollDay(self::T0, ['timezone' => 'Nowhere/Land'] + self::USUAL, self::CALM, new SeededRandom(1));
        $this->assertSame(self::day(0) + 10 * self::HOUR, $plan['start']);
    }
}
