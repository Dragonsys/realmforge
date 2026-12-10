<?php

declare(strict_types=1);

/**
 * Ruleset "falcon": The Glass Falcon. Every game number for this ruleset will live in this file (docs/REALMFORGE_PLAN.md).
 * Only the identity is filled in so far; the rules arrive in the ruleset's build phase.
 */
return [
    'key' => 'falcon',
    // engine family (config/families.php)
    'family' => 'empire',
    'name' => 'The Glass Falcon',
    'tagline' => 'Lead a fantasy county, master its spells and hold the gaze of the Glass Falcon.',
    // DailyTurns, ContinuousWithActions or WorldCalendar (docs/REALMFORGE_PLAN.md#turn-models)
    'turn_model' => 'DailyTurns',
];
