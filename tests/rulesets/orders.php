<?php

declare(strict_types=1);

/**
 * Ruleset "orderstest": a made-up Orders game for the engine's tests, with numbers that mean nothing. Like `test` and `bare` it lives
 * under tests/, is never listed and is never offered by the installer; a test server may run it with game.ruleset set to
 * "orderstest" (Rulesets::load() reads this file for that key and for no other).
 *
 * Two seats face each other across a small grid of plains, hills and one lake. A footman walks the plains and the hills, a ship
 * sails the lake, and a tower stays on the hills it was built on. Turns are settled at 20:00 UTC, the first one twelve hours after
 * the round starts, and orders close five minutes before. A side scores 10 for each unit it still has, and a player may give a
 * unit a name. A side may also give up to two `muster` orders a turn, each naming a place, which no unit carries. A unit may be given
 * three orders of its own too, one for each place an order of a unit may name: `rally` (a place next to it), `recall` (any place of the
 * map) and `disband` (no place).
 */
return [
    'key' => 'orderstest',
    'family' => 'orders',
    'name' => 'Orders Test',
    'tagline' => 'A small made-up game of sealed orders, for the engine tests.',

    'turns' => ['hour' => 20, 'length_hours' => 24, 'first_window_hours' => 12, 'lock_seconds' => 300],

    'map' => [
        'kind' => 'grid',
        'terrain' => [
            'plain' => ['color' => '#9aa987'],
            'hills' => ['color' => '#a08a66'],
            'lake' => ['color' => '#5b86a7', 'start' => false],
        ],
        'layout' => [
            'plain plain hills plain',
            'plain lake plain plain',
            'plain hills plain plain',
        ],
        'rules' => ['fog' => ['mode' => 'explored', 'radius' => 1]],
    ],

    'units' => [
        'footman' => ['power' => 1, 'moves' => true, 'terrain' => ['plain', 'hills']],
        'ship' => ['power' => 1, 'moves' => true, 'terrain' => ['lake'], 'limit' => 2],
        'tower' => ['power' => 2, 'moves' => false, 'terrain' => ['hills'], 'limit' => 2],
    ],

    'sides' => [
        'mode' => 'seats',
        'rename_units' => true,
        'seats' => [
            'north' => ['start' => ['0_0' => 'footman', '2_0' => 'tower']],
            'south' => ['start' => ['3_2' => 'footman', '1_2' => 'tower']],
        ],
    ],

    // a `muster` is an order a side gives as a whole, at a place, up to twice in a turn; a unit may also be given a `rally` (at a place next
    // to it), a `recall` (at any place of the map) or a `disband` (no place)
    'orders' => ['support' => ['enabled' => true, 'foreign' => true],
        'extra' => [
            ['type' => 'muster', 'scope' => 'side', 'place' => 'required', 'per_turn' => 2],
            ['type' => 'rally', 'place' => 'adjacent'],
            ['type' => 'recall', 'scope' => 'unit', 'place' => 'any'],
            ['type' => 'disband', 'place' => 'none'],
        ]],
    'resolution' => ['dislodged' => 'retreat', 'retreat' => ['max_choices' => 3]],
    'idle' => ['dormant_after' => 3, 'out_after' => 6],
    'reports' => ['reveal' => 'seen', 'keep' => 'round'],
    'score' => ['unit' => 10],
];
