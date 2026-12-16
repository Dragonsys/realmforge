<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * A daily clock for the DailyTurns model (docs/ENGINE_PLAN.md, 0.4.0 part 1): the ruleset's `pace.clock` section, and
 * the arithmetic around it. Every day, at `refill_hour` (UTC), each empire's turns arrive at once: with `bank` the
 * day's turns are added to what is left (up to max_turns), without it the empire gets exactly turns_per_day. With
 * `tick` false, spending a turn runs no economy tick. `unit` says whether the turns count as turns or as minutes of
 * the story's day, and `shows_from` (minutes after midnight) the story time the day starts at.
 *
 * A day here is the span from one refill to the next, numbered from the epoch: `empires.clock_day` holds the number of
 * the day an empire was last refilled for, so a refill never happens twice for a day and one that was missed is
 * caught up.
 */
final class DayClock
{
    public const UNITS = ['turns', 'minutes'];

    /** The keys `pace.clock` may hold. */
    public const KEYS = ['refill_hour', 'bank', 'tick', 'unit', 'shows_from'];

    public const DAY = 86400;

    public function __construct(
        public readonly int $perDay,
        public readonly int $maxTurns,
        public readonly int $refillHour = 0,
        public readonly bool $bank = true,
        public readonly bool $tick = true,
        public readonly string $unit = 'turns',
        public readonly ?int $showsFrom = null,
    ) {}

    /** The ruleset's clock, or null for a ruleset that has no `pace.clock` (and for every turn model but DailyTurns). */
    public static function of(RulesetInterface $ruleset): ?self
    {
        if ($ruleset->turnModel() !== TurnModel::DailyTurns) {
            return null;
        }
        $pace = $ruleset->pace();
        $c = $pace['clock'] ?? null;
        if (!is_array($c)) {
            return null;
        }
        return new self((int)$pace['turns_per_day'], (int)$pace['max_turns'], (int)($c['refill_hour'] ?? 0),
            (bool)($c['bank'] ?? true), (bool)($c['tick'] ?? true), (string)($c['unit'] ?? 'turns'),
            isset($c['shows_from']) ? (int)$c['shows_from'] : null);
    }

    /** The number of the day that $now falls in: a day starts at refill_hour. */
    public function day(int $now): int
    {
        return (int)floor(($now - $this->refillHour * 3600) / self::DAY);
    }

    /** The number of the UTC calendar day, which every empire is founded with when its ruleset has no clock. */
    public static function utcDay(int $now): int
    {
        return intdiv($now, self::DAY);
    }

    /** When the next refill comes: the start of the day after the one $now falls in. */
    public function nextRefill(int $now): int
    {
        return ($this->day($now) + 1) * self::DAY + $this->refillHour * 3600;
    }

    /** The most the clock may grow an empire's turns by, over days it missed: the days it takes to fill the bank. */
    public function catchUpDays(): int
    {
        return max(1, (int)ceil($this->maxTurns / max(1, $this->perDay)));
    }

    /**
     * What an empire with $left turns sees: `unit`, `left`, `per_day`, `resets_at` (the next refill, a time) and
     * `shows_at` (the story time, minutes after midnight, or null without `shows_from`). The story's day moves on by
     * what the empire has used of today's turns.
     * @return array{unit:string, left:int, per_day:int, resets_at:int, shows_at:?int}
     */
    public function status(int $left, int $now): array
    {
        return ['unit' => $this->unit, 'left' => $left, 'per_day' => $this->perDay, 'resets_at' => $this->nextRefill($now),
            'shows_at' => $this->showsFrom === null ? null
                : ($this->showsFrom + max(0, min($this->perDay, $this->perDay - $left))) % 1440];
    }

    /** An amount in the clock's unit: "3 turns", "1 turn", or for minutes "2 h 5 min", "45 min", "3 h". */
    public static function format(string $unit, int $n): string
    {
        if ($unit !== 'minutes') {
            return number_format($n) . ' turn' . ($n === 1 ? '' : 's');
        }
        $h = intdiv($n, 60);
        $m = $n % 60;
        return $h === 0 ? $m . ' min' : $h . ' h' . ($m === 0 ? '' : ' ' . $m . ' min');
    }

    /** A cost that may be a range: "2 turns", or "1-3 turns"; for minutes "30 min - 1 h". */
    public static function formatRange(string $unit, int $low, int $high): string
    {
        if ($low === $high) {
            return self::format($unit, $low);
        }
        return $unit === 'minutes' ? self::format($unit, $low) . ' - ' . self::format($unit, $high)
            : number_format($low) . '-' . number_format($high) . ' turns';
    }

    /** A story time given in minutes after midnight, as "7:35 PM". */
    public static function storyTime(int $minutes): string
    {
        $minutes = (($minutes % 1440) + 1440) % 1440;
        $h = intdiv($minutes, 60);
        return sprintf('%d:%02d %s', $h % 12 === 0 ? 12 : $h % 12, $minutes % 60, $h < 12 ? 'AM' : 'PM');
    }
}
