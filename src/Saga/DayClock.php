<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * The arithmetic of the game days (docs/SAGA_PLAN.md#turns-and-time), with no database and no clock of its own: every method is given
 * the time it works from, so a test fixes it.
 *
 * Game days fall on a fixed grid, the way the Orders family's turns do: one begins at the ruleset's `day.hour` (UTC) and the next at
 * every `day.length_hours` from it, which divides the day, so the grid is the same every day. A day is named by its index on the grid,
 * which is the same for every round; the number a player is told counts from the day the round began (number()). A character keeps
 * the index of the day it last began, so what it owes is a comparison of two whole numbers, and a server that was down for two days
 * owes each character two new days, not one.
 */
final readonly class DayClock
{
    private int $step;
    private int $anchor;

    public function __construct(int $hour, private int $lengthHours)
    {
        $this->step = $lengthHours * 3600;
        $this->anchor = $hour * 3600;
    }

    /** @param array{hour:int, length_hours:int} $day SagaRulesetInterface::day() */
    public static function fromDay(array $day): self
    {
        return new self($day['hour'], $day['length_hours']);
    }

    /** The length of a game day in seconds. */
    public function length(): int
    {
        return $this->step;
    }

    /** How many game days make a real day. */
    public function perDay(): int
    {
        return intdiv(24, $this->lengthHours);
    }

    /** The index of the game day that $time is in. */
    public function index(int $time): int
    {
        return (int)floor(($time - $this->anchor) / $this->step);
    }

    /** The moment the game day with this index begins. */
    public function begins(int $index): int
    {
        return $this->anchor + $index * $this->step;
    }

    /** The moment the next game day begins after $time. */
    public function next(int $time): int
    {
        return $this->begins($this->index($time) + 1);
    }

    /**
     * The number of the game day $time is in, counted from the day the round started in (which is day 1). A time before the round has
     * started is in day 1.
     */
    public function number(int $time, int $roundStart): int
    {
        return max(1, $this->index($time) - $this->index($roundStart) + 1);
    }
}
