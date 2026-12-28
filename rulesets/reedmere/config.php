<?php

declare(strict_types=1);

/**
 * Reedmere, the Orders family's demo (docs/ORDERS_PLAN.md, docs/RULESETS.md). Four fen-houses hold the corners of a small
 * river delta. A wide river runs down the middle, and the only place where it can be crossed on foot is a block of four
 * staithes, the landing stages where the stream is shallow. Everything in this file is data: the family turns it into a game.
 *
 * The map is eight columns by six rows. Place keys are <column>_<row>, counted from 0 at the top left, and the wording of
 * each place is in lang/en.php. A warband walks reed beds, fen, hills and staithes, a barge poles the channel and may also
 * come in to a staithe, and a watchtower never leaves the hill it stands on. The staithes are the only ground both a warband
 * and a barge can enter, so they are the only places where a barge's support can help a warband.
 */
return [
    // Turns are settled once a day at 20:00 UTC. Orders close ten minutes before, and the first turn is due at the first
    // 20:00 that falls at least twelve hours after the round starts.
    'turns' => ['hour' => 20, 'length_hours' => 24, 'first_window_hours' => 12, 'lock_seconds' => 600],

    // The delta. The map mirrors itself left to right and top to bottom, so no house starts with an edge.
    'map' => [
        'kind' => 'grid',
        'terrain' => [
            'reeds' => ['color' => '#b3b77c'],
            'fen' => ['color' => '#6f8c68'],
            'hills' => ['color' => '#a58f62'],
            'staithe' => ['color' => '#c8a96b'],
            'channel' => ['color' => '#5b86a7', 'start' => false],
        ],
        'layout' => [
            'reeds reeds reeds channel channel reeds reeds reeds',
            'reeds hills staithe channel channel staithe hills reeds',
            'hills fen fen staithe staithe fen fen hills',
            'hills fen fen staithe staithe fen fen hills',
            'reeds hills staithe channel channel staithe hills reeds',
            'reeds reeds reeds channel channel reeds reeds reeds',
        ],
        // a side sees what lies within two steps of its units, and keeps the places it has seen
        'rules' => ['fog' => ['mode' => 'explored', 'radius' => 2]],
    ],

    'units' => [
        'warband' => ['power' => 1, 'moves' => true, 'terrain' => ['reeds', 'fen', 'hills', 'staithe'], 'limit' => 4],
        'barge' => ['power' => 1, 'moves' => true, 'terrain' => ['channel', 'staithe'], 'limit' => 2],
        'tower' => ['power' => 2, 'moves' => false, 'terrain' => ['hills'], 'limit' => 2],
    ],

    // Four seats, one in each corner. Each house starts with a watchtower on its hill, a warband on the staithe beside it and
    // a barge on the water next to that.
    'sides' => [
        'mode' => 'seats',
        'rename_units' => true,
        'seats' => [
            'alder' => ['start' => ['1_1' => 'tower', '2_1' => 'warband', '3_1' => 'barge']],
            'heron' => ['start' => ['6_1' => 'tower', '5_1' => 'warband', '4_1' => 'barge']],
            'otter' => ['start' => ['1_4' => 'tower', '2_4' => 'warband', '3_4' => 'barge']],
            'sedge' => ['start' => ['6_4' => 'tower', '5_4' => 'warband', '4_4' => 'barge']],
        ],
    ],

    // Support may help any house's unit, a friend's or a rival's, which is what makes the deals worth making. A unit that is
    // pushed out falls back to one of up to three places it listed, or is lost if none is free.
    'orders' => ['support' => ['enabled' => true, 'foreign' => true]],
    'resolution' => ['dislodged' => 'retreat', 'retreat' => ['max_choices' => 3]],

    // A house that writes no orders for three turns in a row is marked dormant, and one more silent turn than that drops it out.
    'idle' => ['dormant_after' => 3, 'out_after' => 4],

    // A house's report tells what it saw happen, and the orders behind what it saw of the others
    'reports' => ['reveal' => 'seen', 'keep' => 'round'],

    // The goal: when the round ends, the house with the most units still standing leads. Each is worth ten points, and a
    // tie goes to the house with more units in play.
    'score' => ['unit' => 10],
    'rankings' => ['tiebreak' => 'units'],

    // Computer players: the staithes are the ground worth holding (the Ford in the middle most of all, being four of them side by
    // side), a raider presses harder and a turtle less, and the account names borrow a few words of the delta
    'computer' => [
        'aggression' => 1.0,
        'personalities' => ['raider' => ['aggression' => 1.3], 'turtle' => ['aggression' => 0.6]],
        'values' => ['terrain' => ['staithe' => 4]],
        'names' => ['players' => ['Reedwick', 'Fenwalker', 'Eelcatcher', 'Sedgewren', 'Ferryman', 'Mudlark', 'Herony']],
    ],

    // Rounds that start on their own are named for the delta's seasons, each used once
    'round' => [
        'names' => ['The Reed Flood', 'The Heron Spring', 'The Low Water', 'The Eel Run', 'The Long Mist', 'The Sedge Harvest'],
    ],

    // the pictures in assets/: the heron medallion in the header (and, smaller, as the tab icon), the delta at golden hour on
    // the front page, a painted tile for each terrain on the map, and a portrait of each unit
    'images' => [
        'logo' => 'logo.webp',
        'banner' => 'banner.webp',
        'favicon' => 'favicon.png',
        'terrain' => ['reeds' => 'terrain-reeds.webp', 'fen' => 'terrain-fen.webp', 'hills' => 'terrain-hills.webp',
            'staithe' => 'terrain-staithe.webp', 'channel' => 'terrain-channel.webp'],
        'units' => ['warband' => 'unit-warband.webp', 'barge' => 'unit-barge.webp', 'tower' => 'unit-tower.webp'],
    ],

    // a cool, green-grey look that sits well with the pictures
    'theme' => [
        'font' => 'humanist',
        'colors' => ['bg' => '#13191a', 'panel' => '#1c2527', 'line' => '#34444a', 'text' => '#e4eae3', 'muted' => '#9aaba5',
            'accent' => '#c8a96b', 'ok' => '#7fc08b', 'bad' => '#e0806c', 'warn' => '#e3b85a'],
    ],
];
