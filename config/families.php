<?php

declare(strict_types=1);

/**
 * The engine families this checkout ships: family key => the class that builds its games (docs/REALMFORGE_PLAN.md,
 * "Game families"). Each ruleset names its family in its manifest, rulesets/<key>/ruleset.json.
 */
return [
    'empire' => \RealmForge\Engine\EmpireFamily::class,
    'orders' => \RealmForge\Orders\OrdersFamily::class,
    'saga' => \RealmForge\Saga\SagaFamily::class,
    'traders' => \RealmForge\Traders\TradersFamily::class,
];
