<?php

declare(strict_types=1);

/**
 * Ruleset "bare": a made-up ruleset with no land, no units and no buildings, the shape of `cornerkings` and `seventh`.
 * The tests check that such a ruleset validates, ticks and plays. Like `test`, it lives under tests/ and is never
 * offered by the installer.
 *
 * A new empire has 1000 gold, 500 food and 100 people, housing for 200, a 20% tax rate and 10 turns; its score is
 * its people.
 */
return [
    'key' => 'bare',
    // engine family (config/families.php)
    'family' => 'empire',
    'name' => 'Bare Realm',
    'tagline' => 'People and gold, nothing else, for the engine tests.',
    'turn_model' => 'DailyTurns',
    'pace' => [
        'turns_per_day' => 10,
        'max_turns' => 10,
        'start_turns' => 10,
        'protection_turns' => 0,
    ],

    'resources' => [
        'gold' => ['start' => 1000, 'role' => 'money'],
        'food' => ['start' => 500, 'role' => 'food'],
    ],

    'population' => [
        'start' => 100,
        'growth' => 0.1,
        'overcrowd_loss' => 0.5,
        'food_per_person' => 1,
        'tax_per_person' => 1,
        'tax_rate' => ['min' => 0, 'default' => 20, 'max' => 50],
        'starvation_loss' => 0.2,
        'base_housing' => 200,
    ],

    'actions' => [
        'pray' => ['turns' => 1, 'boost' => ['growth' => 2]],
    ],

    'unrest' => ['levels' => ['calm', 'angry']],

    'score' => ['population' => 1],
];
