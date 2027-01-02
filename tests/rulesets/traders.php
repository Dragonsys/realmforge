<?php

declare(strict_types=1);

/**
 * Ruleset "traderstest": a made-up Traders game for the engine's tests, with numbers that mean nothing. Like `test`, `orderstest` and
 * `sagatest` it lives under tests/, is never listed and is never offered by the installer; a test server may run it with game.ruleset
 * set to "traderstest" (Rulesets::load() reads this file for that key and for no other).
 *
 * Its universe is sixty sectors in a disc of five hundred light-years, each linked to its neighbours in the chain and given two to four
 * links more, with no more than eight links at any sector. The free-port zone takes a tenth of the sectors (six) and the conflict zone
 * a twelfth (five). A ship earns 2 turns every 2 minutes up to 200, starts with 100, may plot courses of 20 jumps and scans 2 jumps out for a turn;
 * free flight and the long-range scan are on, at 10 light-years a turn. The defaults fill in the rest.
 */
return [
    'key' => 'traderstest',
    'family' => 'traders',
    'name' => 'Traders Test',
    'tagline' => 'A small made-up universe of numbered sectors, for the engine tests.',

    'universe' => [
        'sectors' => 60,
        'radius' => 500,
        'layout' => 'web',
        'extra_links' => ['min' => 2, 'max' => 4],
        'max_links' => 8,
    ],

    'zones' => [
        'free_port' => ['percent' => 10, 'min' => 3],
        'conflict' => ['percent' => 8, 'min' => 5],
    ],

    'turns' => ['per_tick' => 2, 'tick_minutes' => 2, 'cap' => 200, 'active_days' => 30, 'warn_percent' => 90],

    'ship' => ['start_turns' => 100, 'turn_multiplier' => 1],

    'travel' => [
        'max_jumps' => 20,
        'free_flight' => ['enabled' => true, 'speed' => 10, 'cost_multiplier' => 1],
        'long_range_scan' => ['enabled' => true, 'cost' => 1, 'reach' => 2, 'limit' => 150],
    ],
];
