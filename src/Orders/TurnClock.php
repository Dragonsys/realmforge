<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * The arithmetic of the turn deadlines (docs/ORDERS_PLAN.md#turns-and-the-deadline), with no database and no clock of its own:
 * every method is given the time it works from, so a test fixes it.
 *
 * Deadlines fall on a fixed grid: the hour `turns.hour` (UTC) and then every `turns.length_hours` from it (which divides the day,
 * so the grid is the same every day). Turns are stored rows that are settled exactly once, so this class never counts elapsed
 * turns; it only says where the next deadline falls. In particular it never gives a deadline in the past, which is what stops a
 * server that was down for two days from settling two turns in a burst: the overdue turn is settled once, and the next one is
 * due at the first fixed hour after that moment.
 */
final readonly class TurnClock
{
    private int $step;
    private int $anchor;

    public function __construct(int $hour, private int $lengthHours, private int $firstWindowHours, private int $lockSeconds)
    {
        $this->step = $lengthHours * 3600;
        $this->anchor = $hour * 3600;
    }

    /** @param array{hour:int, length_hours:int, first_window_hours:int, lock_seconds:int} $turns OrdersRulesetInterface::turns() */
    public static function fromTurns(array $turns): self
    {
        return new self($turns['hour'], $turns['length_hours'], $turns['first_window_hours'], $turns['lock_seconds']);
    }

    /** The length of a turn in seconds. */
    public function length(): int
    {
        return $this->step;
    }

    /** The first moment on the grid at or after $time. */
    public function atOrAfter(int $time): int
    {
        $past = (($time - $this->anchor) % $this->step + $this->step) % $this->step;
        return $past === 0 ? $time : $time + $this->step - $past;
    }

    /**
     * The deadline of the first turn of a round that starts at $now: the first fixed hour at least `first_window_hours` away, and
     * always after $now, so a round started at 19:55 does not close its first turn five minutes later.
     */
    public function firstDeadline(int $now): int
    {
        return $this->atOrAfter(max($now + $this->firstWindowHours * 3600, $now + 1));
    }

    /**
     * The deadline of the turn that opens when a turn with deadline $previous is settled at $now: the next fixed hour after
     * $previous, which is $previous plus one turn length, unless that has passed too (the server was down), in which case it is
     * the first fixed hour after $now. An admin may have moved $previous off the grid; the next one is back on it.
     */
    public function nextDeadline(int $previous, int $now): int
    {
        $next = $this->atOrAfter($previous + 1);
        return $next > $now ? $next : $this->atOrAfter($now + 1);
    }

    /** Whether the deadline has been reached, so the turn is due to be settled. */
    public function due(int $deadline, int $now): bool
    {
        return $now >= $deadline;
    }

    /** Whether an order may still be written or changed: the deadline is more than `lock_seconds` away. */
    public function ordersOpen(int $deadline, int $now): bool
    {
        return $now < $deadline - $this->lockSeconds;
    }

    public function secondsLeft(int $deadline, int $now): int
    {
        return max(0, $deadline - $now);
    }

    /** Whether the turns are as long as a day, which is when the core's `round.daily` hook fires after each settlement. */
    public function isDaily(): bool
    {
        return $this->lengthHours === 24;
    }
}
