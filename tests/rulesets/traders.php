<?php

declare(strict_types=1);

/**
 * Ruleset "traderstest": a made-up Traders game for the engine's tests, with numbers that mean nothing. Like `test`, `orderstest` and
 * `sagatest` it lives under tests/, is never listed and is never offered by the installer; a test server may run it with game.ruleset
 * set to "traderstest" (Rulesets::load() reads this file for that key and for no other).
 *
 * Its universe is sixty sectors in a disc of five hundred light-years, each linked to its neighbours in the chain and given two to four
 * links more, with no more than eight links at any sector. The free-port zone takes a tenth of the sectors (six) and the conflict zone
 * a twelfth (five), and the defaults fill in the rest.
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
];
