<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * New empires are untouchable for a while, measured the way their turn model counts time: spent turns (DailyTurns),
 * hours (ContinuousWithActions) or in-game days (WorldCalendar), all from the ruleset's pace.
 */
final class Protection
{
    public function __construct(private RulesetInterface $ruleset, private Clock $clock) {}

    public function active(Empire $e): bool
    {
        return $this->remaining($e) > 0;
    }

    /**
     * What is left of the protection: turns for DailyTurns, otherwise seconds. 0 when it is over, or when the empire
     * left it early.
     */
    public function remaining(Empire $e): int
    {
        if ($e->protectionEndedAt !== null) {
            return 0;
        }
        $pace = $this->ruleset->pace();
        $left = match ($this->ruleset->turnModel()) {
            TurnModel::DailyTurns => $pace['protection_turns'] - $e->turnsUsed,
            TurnModel::ContinuousWithActions => $e->createdAt + $pace['protection_hours'] * 3600 - $this->clock->now(),
            TurnModel::WorldCalendar => $e->createdAt + $pace['protection_days'] * $pace['day_minutes'] * 60 - $this->clock->now(),
        };
        return max(0, $left);
    }
}
