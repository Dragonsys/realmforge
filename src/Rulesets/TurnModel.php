<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

/**
 * How time passes in a ruleset (docs/REALMFORGE_PLAN.md#turn-models). The pace numbers for each model live in the
 * ruleset's `pace` config section; RulesetSchema lists which keys each model needs.
 */
enum TurnModel: string
{
    /** Turns accrue on a schedule and bank to a cap; spending one runs a tick and allows one action. */
    case DailyTurns = 'DailyTurns';

    /** A scheduled economy tick for every empire; separate action turns pay for orders and other offensive actions. */
    case ContinuousWithActions = 'ContinuousWithActions';

    /** A shared in-game day; each empire gets a set number of planned actions per day, the rest are auto-played. */
    case WorldCalendar = 'WorldCalendar';

    /** @return array<string,array{0:int,1:?int}> pace key => [minimum, maximum or null] this model needs */
    public function paceKeys(): array
    {
        return match ($this) {
            self::DailyTurns => [
                'turns_per_day' => [1, 1440],
                'max_turns' => [1, null],
                'start_turns' => [0, null],
                'protection_turns' => [0, null],
            ],
            self::ContinuousWithActions => [
                // an economy tick every tick_minutes; the ruleset's per-turn numbers are per turn_minutes
                'tick_minutes' => [1, 1440],
                'turn_minutes' => [1, 10080],
                'action_turns_per_day' => [1, 1440],
                'max_action_turns' => [1, null],
                'start_action_turns' => [0, null],
                'protection_hours' => [0, null],
            ],
            self::WorldCalendar => [
                'day_minutes' => [1, 10080],
                'actions_per_day' => [1, 100],
                'queue_days' => [0, 100],
                'protection_days' => [0, null],
            ],
        };
    }
}
