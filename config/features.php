<?php

declare(strict_types=1);

/**
 * The shared features this checkout ships (docs/REALMFORGE_PLAN.md#shared-features): feature key => its class and the
 * families allowed to use it. A family listed here needs an adapter for each contract the feature names; adding a
 * family to a feature is one line here plus its adapters. A ruleset switches a feature on with a config section named
 * after its key.
 */
return [
    'pools' => ['class' => \RealmForge\Shared\Pools\PoolsFeature::class, 'families' => ['empire']],
    'bank' => ['class' => \RealmForge\Shared\Bank\BankFeature::class, 'families' => ['empire']],
    'daily_titles' => ['class' => \RealmForge\Shared\Titles\TitlesFeature::class, 'families' => ['empire']],
    'offers' => ['class' => \RealmForge\Shared\Offers\OffersFeature::class, 'families' => ['empire']],
    'events' => ['class' => \RealmForge\Shared\Events\EventsFeature::class, 'families' => ['empire']],
];
