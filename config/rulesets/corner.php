<?php

declare(strict_types=1);

/**
 * Ruleset "corner": Corner Kings, an optional fifth ruleset. Every game number for this ruleset will live in this file
 * (docs/REALMFORGE_PLAN.md#ruleset-corner-corner-kings). Only the identity is filled in so far; the rules arrive in
 * the ruleset's build phase.
 */
return [
    'key' => 'corner',
    // engine family (config/families.php)
    'family' => 'empire',
    'name' => 'Corner Kings',
    'tagline' => 'Run the best food stand in the city, hire the best cooks, and buy out the famous diner.',
    // DailyTurns, ContinuousWithActions or WorldCalendar (docs/REALMFORGE_PLAN.md#turn-models)
    'turn_model' => 'DailyTurns',
];
