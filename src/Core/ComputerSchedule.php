<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * When a computer player plays: each has a time zone and a daily play window (a local start hour and a length in hours, which
 * may run past midnight) and wakes a few times inside it, at uneven gaps, like a person who checks in now and then. Outside
 * the window it sleeps. All of it is arithmetic on a time and the player's numbers, so a test fixes the clock and the dice.
 */
final class ComputerSchedule
{
    /** Time zones a player may live in, spread round the world. */
    public const ZONES = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'America/Halifax',
        'America/Sao_Paulo', 'Europe/London', 'Europe/Madrid', 'Europe/Berlin', 'Europe/Helsinki', 'Africa/Johannesburg',
        'Asia/Kolkata', 'Asia/Singapore', 'Asia/Tokyo', 'Australia/Sydney', 'Pacific/Auckland'];

    /**
     * A new player's rhythm: a zone, when the window opens, how long it is and how many sessions it holds.
     * @return array{timezone:string, play_start:int, play_hours:int, sessions:int}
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

    /**
     * The play window that holds $now, or the next one when none does: [start, end] as Unix times.
     * @return array{0:int, 1:int, 2:bool} start, end and whether $now is inside it
     */
    public static function window(int $now, string $timezone, int $start, int $hours): array
    {
        $zone = self::zone($timezone);
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        $length = max(1, min(23, $hours)) * 3600;
        foreach ([-1, 0, 1] as $offset) {
            $opens = $local->setTime(max(0, min(23, $start)), 0)->modify(($offset >= 0 ? '+' : '') . $offset . ' day')->getTimestamp();
            if ($now < $opens + $length && ($now >= $opens || $offset >= 0)) {
                return [$opens, $opens + $length, $now >= $opens];
            }
        }
        $opens = $local->setTime(max(0, min(23, $start)), 0)->modify('+2 day')->getTimestamp();
        return [$opens, $opens + $length, false];
    }

    /** Whether the player is in their play window at $now. */
    public static function awake(int $now, string $timezone, int $start, int $hours): bool
    {
        return self::window($now, $timezone, $start, $hours)[2];
    }

    /**
     * The next time the player wakes: a gap on from $now while the window lasts (each session's gap is the window's length over
     * its sessions, from half to one and a half times), otherwise a little after the next window opens.
     */
    public static function nextWake(int $now, string $timezone, int $start, int $hours, int $sessions, Random $random): int
    {
        $gap = max(600, (int)(max(1, min(23, $hours)) * 3600 / max(1, $sessions)));
        [$opens, $closes, $inside] = self::window($now, $timezone, $start, $hours);
        if ($inside) {
            $next = $now + (int)($gap * $random->between(0.5, 1.5));
            if ($next < $closes) {
                return $next;
            }
            [$opens] = self::window($closes + 1, $timezone, $start, $hours);
        }
        return $opens + (int)($gap * $random->between(0, 0.5));
    }

    /** How many sessions are left in the player's window, this one included (1 outside it): the turns are shared among them. */
    public static function sessionsLeft(int $now, string $timezone, int $start, int $hours, int $sessions): int
    {
        [, $closes, $inside] = self::window($now, $timezone, $start, $hours);
        if (!$inside) {
            return 1;
        }
        $gap = max(600, (int)(max(1, min(23, $hours)) * 3600 / max(1, $sessions)));
        return max(1, (int)ceil(($closes - $now) / $gap));
    }
}
