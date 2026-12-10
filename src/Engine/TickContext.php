<?php

declare(strict_types=1);

namespace Realmforge\Engine;

/**
 * What the engine tells a ruleset when it runs one tick for one empire.
 *
 * - $action: the focus action the turn was spent on (a key from the ruleset's `actions`), or null for a plain tick
 *   (a scheduled economy tick, or an auto-played day).
 * - $scale: the share of a full turn this tick stands for. DailyTurns and WorldCalendar ticks are 1.0; a
 *   ContinuousWithActions ruleset that ticks every 10 minutes but states its numbers per hour passes 1/6.
 * - $protected: the empire is still under new-empire protection.
 */
final readonly class TickContext
{
    public function __construct(
        public ?string $action = null,
        public float $scale = 1.0,
        public bool $protected = false,
        public int $now = 0,
    ) {}
}
