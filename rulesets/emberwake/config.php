<?php

declare(strict_types=1);

/**
 * Emberwake, the Traders family's demo (docs/TRADERS_PLAN.md, docs/RULESETS.md). A round is played in a small cluster of stars: 120
 * numbered sectors in a disc 400 light-years across, with sector 1, where every captain begins, at its heart. Everything in this file is
 * data: the family turns it into a game, and the wording of the zones and of every page is in lang/en.php.
 *
 * It is small on purpose, and it grows with the family. This is what phase 2 can use: the universe and its zones, and the captain's ship
 * with its turns and its ways of travelling. Each later phase adds the sections it builds (ship classes, ports and trade), so the demo keeps
 * using every feature the family has.
 *
 * Every sector is linked to the next in a chain that closes into a loop, and is given two to four more links besides, most of them to
 * its neighbours in space, so the cluster is a web and not a line; no sector has more than ten. Concord Space is sector 1 and the
 * sectors it is linked to. A free-port zone and a conflict zone each take about a twelfth of the cluster (ten sectors) in one piece,
 * grown from a random start, and the rest is open space.
 *
 * A captain starts with 200 turns and earns 2 every 2 minutes, up to 1,500 (a day and a quarter of waiting), and plays on as long as it has
 * been seen in the last 30 days. Free flight and the long-range scan are both on, and every captain sees the whole galaxy map.
 */
return [
    'universe' => [
        'sectors' => 120,
        'radius' => 400,
        'layout' => 'web',
        'extra_links' => ['min' => 2, 'max' => 4],
        'max_links' => 10,
        'name' => 'Ember {n}',
    ],

    'zones' => [
        'free_port' => ['percent' => 8, 'min' => 3],
        'conflict' => ['percent' => 8, 'min' => 3],
        // dark space, the calm green of Concord lamps, the amber of the free ports and the red of the conflict zone
        'colors' => ['open' => '#3a3f55', 'concord' => '#4f9d77', 'free_port' => '#d9a441', 'conflict' => '#c0503f'],
    ],

    'turns' => ['per_tick' => 2, 'tick_minutes' => 2, 'cap' => 1500, 'active_days' => 30, 'warn_percent' => 90],

    'ship' => ['start_turns' => 200, 'turn_multiplier' => 1],

    'travel' => [
        'max_jumps' => 20,
        // from the heart of the cluster to its edge is 400 light-years, so about 34 turns at this speed
        'free_flight' => ['enabled' => true, 'speed' => 12, 'cost_multiplier' => 1],
        'long_range_scan' => ['enabled' => true, 'cost' => 1, 'reach' => 2, 'limit' => 150],
        'fog' => 'none',
    ],

    // embers and soot: a dark, warm look for a cluster of cooling stars
    'theme' => [
        'font' => 'humanist',
        'colors' => ['bg' => '#17120f', 'panel' => '#241b16', 'line' => '#4b3a30', 'text' => '#f0e7df', 'muted' => '#b5a498',
            'accent' => '#e8893e', 'ok' => '#8cc98b', 'bad' => '#e37b6b', 'warn' => '#e3b95c'],
    ],
];
