<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * When a computer player plays. Each has a usual rhythm (a time zone, a local start hour, a number of play hours, a number of
 * sessions), and no two days are alike: every local day the player gets a plan rolled from that rhythm with the game's dice
 * (docs/CORE_SPEC.md#computer-players): the window opens earlier or later and runs shorter or longer, it holds more or fewer
 * sessions, now and then the day is a day off, and now and then there is one extra session outside the window, but not in the dead
 * of the night unless the player is a night owl. The plan is rolled from `Random`, never from anything a person can see (the user id,
 * the date), and ComputerPlayers keeps it in the database, so the scheduler and the worker agree on it and a restart does not change
 * it. Inside the window a session's gap to the next is drawn from a wide, skewed spread (a quick return after minutes now and then,
 * a long gap the rest of the time). All of it is arithmetic on a time, the player's numbers and the dice, so a test fixes the clock
 * and the dice.
 *
 * @phpstan-type Rhythm array{timezone:string, play_start:int, play_hours:int, sessions:int}
 * @phpstan-type Options array{drift_hours:int, length_percent:int, session_drift:int, day_off_percent:int, extra_percent:int}
 * @phpstan-type Plan array{date:int, start:int, end:int, sessions:int, done:int, off:bool, extra:?int}
 */
final class ComputerSchedule
{
    /** Time zones a player may live in, spread round the world. */
    public const ZONES = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'America/Halifax',
        'America/Sao_Paulo', 'Europe/London', 'Europe/Madrid', 'Europe/Berlin', 'Europe/Helsinki', 'Africa/Johannesburg',
        'Asia/Kolkata', 'Asia/Singapore', 'Asia/Tokyo', 'Australia/Sydney', 'Pacific/Auckland'];

    /** How long an extra session stays open once it begins, in seconds (the timed task may be a little late). */
    public const EXTRA_SECONDS = 1800;

    /** The shortest and longest a rolled window may be, in seconds (the player's own usual length may lie outside them). */
    private const MIN_WINDOW = 7200;
    private const MAX_WINDOW = 64800;

    private const MAX_SESSIONS = 8;

    /** The chance in a hundred that a gap is a quick return, and its length in seconds. */
    private const QUICK_PERCENT = 20;
    private const QUICK_MIN = 180;
    private const QUICK_MAX = 1200;

    /** The local hours that are the dead of the night: from, up to but not including. */
    private const DEAD_FROM = 1;
    private const DEAD_TO = 5;

    /** The gap kept between a window and an extra session, or between two days' plans, in seconds. */
    private const MARGIN = 1800;

    /**
     * A new player's usual rhythm: a zone, when the window opens, how long it is and how many sessions it holds.
     * @return Rhythm
     */
    public static function roll(Random $random): array
    {
        $pick = static fn(int $low, int $high): int => (int)floor($random->between($low, $high + 0.999));
        $zone = self::ZONES[min(count(self::ZONES) - 1, $pick(0, count(self::ZONES) - 1))];
        $hours = $pick(4, 12);
        return ['timezone' => $zone, 'play_start' => $pick(6, 21), 'play_hours' => $hours,
            'sessions' => max(2, min(6, intdiv($hours, 2) + $pick(0, 1)))];
    }

    /** A zone name PHP knows, else UTC. */
    private static function zone(string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name);
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /** The local midnight that starts the local day holding $at. */
    private static function midnight(int $at, \DateTimeZone $zone): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->setTime(0, 0);
    }

    /** The Unix time of a minute of the local day that starts at $midnight. */
    private static function minute(\DateTimeImmutable $midnight, int $minute): int
    {
        return $midnight->setTime(intdiv($minute, 60), $minute % 60)->getTimestamp();
    }

    /** Noon of the local day after the local date $date (YYYYMMDD): a time that is certainly on that day. */
    private static function noonAfter(int $date, string $timezone): int
    {
        $day = \DateTimeImmutable::createFromFormat('!Ymd', (string)$date, self::zone($timezone));
        return $day === false ? 0 : $day->setTime(12, 0)->modify('+1 day')->getTimestamp();
    }

    /**
     * Whether the player's usual hours take in the dead of the night: such a player may also play an extra session then.
     * @param Rhythm $rhythm
     */
    public static function nightOwl(array $rhythm): bool
    {
        for ($i = 0, $n = max(1, min(23, $rhythm['play_hours'])); $i < $n; $i++) {
            $hour = ($rhythm['play_start'] + $i) % 24;
            if ($hour >= self::DEAD_FROM && $hour < self::DEAD_TO) {
                return true;
            }
        }
        return false;
    }

    /**
     * The plan for the local day that holds $at. A day off has no window (its window is empty and ends at the next local midnight).
     * @param Rhythm $rhythm @param Options $opts
     * @param int $notBefore nothing opens before this (the end of the day before's window, which may run past midnight, and a margin)
     * @return Plan
     */
    public static function rollDay(int $at, array $rhythm, array $opts, Random $random, int $notBefore = 0): array
    {
        $zone = self::zone($rhythm['timezone']);
        $midnight = self::midnight($at, $zone);
        $date = (int)$midnight->format('Ymd');
        $chance = static fn(int $percent): bool => $percent > 0 && $random->between(0, 100) < $percent;
        if ($chance($opts['day_off_percent'])) {
            $next = $midnight->modify('+1 day')->getTimestamp();
            return ['date' => $date, 'start' => $next, 'end' => $next, 'sessions' => 0, 'done' => 0, 'off' => true, 'extra' => null];
        }
        $usual = max(1, min(23, $rhythm['play_hours'])) * 3600;
        $minute = (int)round(($rhythm['play_start'] + $random->between(-$opts['drift_hours'], $opts['drift_hours'])) * 60);
        $minute = max(0, min(23 * 60 + 30, $minute));
        $length = (int)round($usual * (1 + $random->between(-$opts['length_percent'], $opts['length_percent']) / 100) / 60) * 60;
        $length = max(min(self::MIN_WINDOW, $usual), min(max(self::MAX_WINDOW, $usual), $length));
        $start = max(self::minute($midnight, $minute), $notBefore);
        $end = $start + $length;
        $sessions = $rhythm['sessions'] + (int)floor($random->between(-$opts['session_drift'], $opts['session_drift'] + 0.999));
        $extra = null;
        if ($chance($opts['extra_percent'])) {
            $owl = self::nightOwl($rhythm);
            for ($try = 0; $try < 24 && $extra === null; $try++) {
                $m = (int)floor($random->between(0, 1439.99));
                $t = self::minute($midnight, $m);
                $dead = intdiv($m, 60) >= self::DEAD_FROM && intdiv($m, 60) < self::DEAD_TO;
                if (($t >= $start - self::MARGIN && $t < $end + self::MARGIN) || $t < $notBefore || ($dead && !$owl)) {
                    continue;
                }
                $extra = $t;
            }
        }
        return ['date' => $date, 'start' => $start, 'end' => $end, 'sessions' => max(1, min(self::MAX_SESSIONS, $sessions)), 'done' => 0,
            'off' => false, 'extra' => $extra];
    }

    /**
     * The plan that holds $now or comes next: the stored one while it has anything left, else a new one for the day that is on (or the
     * day after when that day's window is over already).
     * @param ?Plan $stored @param Rhythm $rhythm @param Options $opts
     * @return Plan
     */
    public static function plan(?array $stored, int $now, array $rhythm, array $opts, Random $random): array
    {
        $plan = $stored;
        for ($i = 0; $i < 4 && ($plan === null || self::spent($plan, $now)); $i++) {
            $at = $plan === null ? $now : max($now, self::noonAfter($plan['date'], $rhythm['timezone']));
            $plan = self::rollDay($at, $rhythm, $opts, $random, $plan === null ? 0 : $plan['end'] + self::MARGIN);
        }
        return $plan ?? self::rollDay($now, $rhythm, $opts, $random);
    }

    /**
     * Whether the plan has nothing left at $now: its window and its extra session are over.
     * @param Plan $plan
     */
    public static function spent(array $plan, int $now): bool
    {
        return $now >= $plan['end'] && ($plan['extra'] === null || $now >= $plan['extra'] + self::EXTRA_SECONDS);
    }

    /** @param Plan $plan */
    private static function inWindow(array $plan, int $now): bool
    {
        return !$plan['off'] && $now >= $plan['start'] && $now < $plan['end'];
    }

    /**
     * Whether the player is awake at $now: inside the window, or inside the extra session.
     * @param Plan $plan
     */
    public static function awake(array $plan, int $now): bool
    {
        return self::inWindow($plan, $now)
            || (!$plan['off'] && $plan['extra'] !== null && $now >= $plan['extra'] && $now < $plan['extra'] + self::EXTRA_SECONDS);
    }

    /**
     * How many sessions are left in the window, this one included (1 outside it, and in the extra session): the turns are shared among
     * them.
     * @param Plan $plan
     */
    public static function sessionsLeft(array $plan, int $now): int
    {
        return self::inWindow($plan, $now) ? max(1, $plan['sessions'] - $plan['done']) : 1;
    }

    /**
     * The time of a plan's first session: a little after the window opens, or the extra session when that comes first; a day off has
     * none, and the player wakes a little after its end (the next local midnight) to roll the next day.
     * @param Plan $plan
     */
    public static function firstWake(array $plan, Random $random): int
    {
        if ($plan['off']) {
            return $plan['end'] + (int)$random->between(300, 3600);
        }
        $first = self::opening($plan, $random);
        return $plan['extra'] !== null ? min($first, $plan['extra']) : $first;
    }

    /** @param Plan $plan */
    private static function opening(array $plan, Random $random): int
    {
        $each = ($plan['end'] - $plan['start']) / max(1, $plan['sessions']);
        return $plan['start'] + (int)min(3600, $each * $random->between(0, 0.45));
    }

    /**
     * The next time the player wakes after a wake at $now, and the plan to keep. A session in the window counts against it ($counts:
     * false for the admin's Wake now, which is no part of the plan). The gap to the next session is a fraction of what is left of the
     * window over the sessions that are left: a quick return of a few minutes one time in five, otherwise half to one and four fifths of
     * that share. With no session left today (or a day off), the next day's plan is rolled and its first session is the next wake.
     * @param Plan $plan @param Rhythm $rhythm @param Options $opts
     * @return array{0:Plan, 1:int}
     */
    public static function nextWake(int $now, array $plan, array $rhythm, array $opts, Random $random, bool $counts = true): array
    {
        if ($counts && self::inWindow($plan, $now)) {
            $plan['done']++;
        }
        $times = [];
        if (!$plan['off']) {
            $left = $plan['end'] - $now;
            $remaining = $plan['sessions'] - $plan['done'];
            if ($now < $plan['start']) {
                $times[] = self::opening($plan, $random);
            } elseif ($now < $plan['end'] && $remaining > 0 && $left > 600) {
                $gap = $random->between(0, 100) < self::QUICK_PERCENT
                    ? $random->between(self::QUICK_MIN, self::QUICK_MAX)
                    : $left / ($remaining + 0.5) * $random->between(0.5, 1.8);
                $next = $now + (int)$gap;
                $times[] = $next > $plan['end'] - 300 ? $now + (int)($left * $random->between(0.3, 0.9)) : $next;
            }
            if ($plan['extra'] !== null && $plan['extra'] > $now) {
                $times[] = $plan['extra'];
            }
        }
        if ($times !== []) {
            return [$plan, max($now + 1, min($times))];
        }
        $next = self::rollDay(max($now, self::noonAfter($plan['date'], $rhythm['timezone'])), $rhythm, $opts, $random, $plan['end'] + self::MARGIN);
        return [$next, max($now + 1, self::firstWake($next, $random))];
    }

    /**
     * A plan in plain words, in the player's own time, for the admin's page.
     * @param Plan $plan
     */
    public static function describe(array $plan, string $timezone): string
    {
        $zone = self::zone($timezone);
        $local = static fn(int $t, string $format): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format($format);
        $date = sprintf('%04d-%02d-%02d', intdiv($plan['date'], 10000), intdiv($plan['date'], 100) % 100, $plan['date'] % 100);
        $head = "$date ($timezone):";
        if ($plan['off']) {
            return "$head a day off, no sessions.";
        }
        $next = $local($plan['end'], 'Ymd') !== (string)$plan['date'] ? ' (the next morning)' : '';
        $text = sprintf('%s plays from %s to %s%s, up to %d session(s), %d played', $head, $local($plan['start'], 'H:i'),
            $local($plan['end'], 'H:i'), $next, $plan['sessions'], $plan['done']);
        return $text . ($plan['extra'] === null ? '' : ', and once at ' . $local($plan['extra'], 'H:i') . ' outside its window') . '.';
    }

    /**
     * When, within the next $cap seconds of a run of the timed task, to wake each player so they do not all act in the second the run
     * began: a player that is due a little later wakes at its own time, one that is overdue wakes after a short random pause that grows
     * with how late it is. Never more than $cap.
     * @param array<int,int> $dueAt each player's next wake (Unix time), by key
     * @return array<int,float> seconds after the run began, by key, earliest first
     */
    public static function spread(array $dueAt, int $now, int $cap, Random $random): array
    {
        $out = [];
        foreach ($dueAt as $key => $at) {
            $out[$key] = $at > $now ? (float)min($cap, $at - $now) : $random->between(0, min($cap, 10 + $now - $at));
        }
        asort($out);
        return $out;
    }
}
