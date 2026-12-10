<?php

declare(strict_types=1);

/**
 * Ruleset "solar": Sovereign Stars. Every game number for this ruleset will live in this file (docs/REALMFORGE_PLAN.md).
 * Only the identity is filled in so far; the rules arrive in the ruleset's build phase.
 */
return [
    'key' => 'solar',
    // engine family (config/families.php)
    'family' => 'empire',
    'name' => 'Sovereign Stars',
    'tagline' => 'Settle planets, run a star empire and send fleets across the void.',
    // DailyTurns, ContinuousWithActions or WorldCalendar (docs/REALMFORGE_PLAN.md#turn-models)
    'turn_model' => 'ContinuousWithActions',
];
