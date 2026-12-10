<?php

declare(strict_types=1);

/**
 * Ruleset "arcadia": Shires of Arcady. Every game number for this ruleset will live in this file (docs/REALMFORGE_PLAN.md).
 * Only the identity is filled in so far; the rules arrive in the ruleset's build phase.
 */
return [
    'key' => 'arcadia',
    // engine family (config/families.php)
    'family' => 'empire',
    'name' => 'Shires of Arcady',
    'tagline' => 'Steward a medieval shire one day at a time, season after season.',
    // DailyTurns, ContinuousWithActions or WorldCalendar (docs/REALMFORGE_PLAN.md#turn-models)
    'turn_model' => 'WorldCalendar',
];
