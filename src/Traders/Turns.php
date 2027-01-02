<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * The arithmetic of a ship's turns (docs/TRADERS_PARITY.md rows U-17 to U-19), with no database and no clock of its own: every method is
 * given the time it works from, so a test fixes it.
 *
 * A ship holds `turns` as of the moment `at`. Turns come in ticks, `per_tick` of them every `tick_minutes` minutes, and nothing runs on a
 * clock to hand them out: whenever a ship is next seen, the ticks it is owed since `at` are paid in that one step (accrue()), up to the cap,
 * and what is above the cap is lost. A ship earns only while its captain has been active in the last `active_days` days, so the time after
 * that is not paid for, and a captain who comes back starts counting again from the moment it did.
 *
 * What a jump costs is kept in hundredths of a turn, so a ship that pays half a turn a jump pays nothing for one jump and a whole turn for
 * two: charge() splits the hundredths a ship owes into the whole turns to take and the fraction it carries to its next action.
 */
final readonly class Turns
{
    public int $tickSeconds;
    private int $activeSeconds;

    /** @param array{per_tick:int, tick_minutes:int, cap:int, active_days:int, warn_percent:int} $rules TradersRulesetInterface::turns() */
    public function __construct(private array $rules)
    {
        $this->tickSeconds = $rules['tick_minutes'] * 60;
        $this->activeSeconds = $rules['active_days'] * 86400;
    }

    public function cap(): int
    {
        return $this->rules['cap'];
    }

    public function perTick(): int
    {
        return $this->rules['per_tick'];
    }

    /**
     * The turns a ship holds at $now and the moment its next tick counts from. $lastActive is when its captain last did something with it.
     * @return array{turns:int, at:int}
     */
    public function accrue(int $turns, int $at, int $lastActive, int $now): array
    {
        $end = min($now, $lastActive + $this->activeSeconds);
        $ticks = $end > $at ? intdiv($end - $at, $this->tickSeconds) : 0;
        $held = $turns >= $this->cap() ? $turns : min($this->cap(), $turns + $ticks * $this->perTick());
        // a full ship has nothing to count towards, and one whose captain was away too long starts counting when it is seen again
        $restart = $held >= $this->cap() || $end < $now;
        return ['turns' => $held, 'at' => $restart ? max($at, $now) : $at + $ticks * $this->tickSeconds];
    }

    /** Seconds until a ship holding $turns at the moment $at is full, as of $now; 0 when it is. */
    public function fullIn(int $turns, int $at, int $now): int
    {
        if ($turns >= $this->cap()) {
            return 0;
        }
        $ticks = (int)ceil(($this->cap() - $turns) / $this->perTick());
        return max(0, $at + $ticks * $this->tickSeconds - $now);
    }

    /** The number of turns from which a ship is warned that it is nearly full. */
    public function warnAt(): int
    {
        return max(1, (int)ceil($this->cap() * $this->rules['warn_percent'] / 100));
    }

    /**
     * How a ship's turns stand against the cap: `max`, the warning mark `warn_at`, `near` (at or past the mark, and not full), `full`, and
     * `full_in`, the seconds until it is full.
     * @return array{max:int, warn_at:int, near:bool, full:bool, full_in:int}
     */
    public function status(int $turns, int $at, int $now): array
    {
        $full = $turns >= $this->cap();
        return ['max' => $this->cap(), 'warn_at' => $this->warnAt(), 'near' => !$full && $turns >= $this->warnAt(), 'full' => $full,
            'full_in' => $this->fullIn($turns, $at, $now)];
    }

    /**
     * What a cost in hundredths of a turn is, paid by a ship that carries $frac hundredths already owed: the whole turns to take and the
     * fraction to carry.
     * @return array{whole:int, frac:int}
     */
    public static function charge(int $hundredths, int $frac): array
    {
        $total = $frac + $hundredths;
        return ['whole' => intdiv($total, 100), 'frac' => $total % 100];
    }

    /**
     * The turns a free flight of $distance light-years takes (row U-24), before the ship's own multiplier: the distance over the speed, times
     * the ruleset's cost multiplier, rounded up, and never less than one.
     */
    public static function flight(float $distance, int|float $speed, int|float $costMultiplier): int
    {
        // rounded first, so a flight that is exactly three turns is not four for a stray digit at the end of a float
        return max(1, (int)ceil(round($distance / $speed * $costMultiplier, 6)));
    }

    /** A multiplier such as 0.5 as the hundredths the game keeps (50). */
    public static function hundredths(int|float|string $multiplier): int
    {
        return (int)round((float)$multiplier * 100);
    }
}
