<?php

declare(strict_types=1);

/**
 * Ruleset "barren": Ashen Baronies. Every game number for this ruleset will live in this file (docs/REALMFORGE_PLAN.md).
 * Only the identity is filled in so far; the rules arrive in the ruleset's build phase.
 */
return [
    'key' => 'barren',
    // engine family (config/families.php)
    'family' => 'empire',
    'name' => 'Ashen Baronies',
    'tagline' => 'Rebuild a barony from the ashes and take what your neighbours cannot hold.',
    // DailyTurns, ContinuousWithActions or WorldCalendar (docs/REALMFORGE_PLAN.md#turn-models)
    'turn_model' => 'DailyTurns',
];
