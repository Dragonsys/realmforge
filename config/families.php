<?php

declare(strict_types=1);

/**
 * The engine families this checkout ships: family key => the class that builds its games (docs/REALMFORGE_PLAN.md,
 * "Game families"). Each ruleset names its family in config/rulesets/<key>.php. Saga and Traders join here later.
 */
return [
    'empire' => \RealmForge\Engine\EmpireFamily::class,
];
