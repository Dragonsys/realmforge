<?php

declare(strict_types=1);

/**
 * Emberwake, the Traders family's demo (docs/TRADERS_PLAN.md, docs/RULESETS.md). A round is played in a small cluster of stars: 120
 * numbered sectors in a disc 400 light-years across, with sector 1, where every captain begins, at its heart. Everything in this file is
 * data: the family turns it into a game, and the wording of the zones and of every page is in lang/en.php.
 *
 * It is small on purpose, and it grows with the family. This is what part 1 of phase 2 can use (the universe and its zones); each later
 * part adds the sections that part builds (ships, turns, travel, then ports and trade), so the demo keeps using every feature the family has.
 *
 * Every sector is linked to the next in a chain that closes into a loop, and is given two to four more links besides, most of them to
 * its neighbours in space, so the cluster is a web and not a line; no sector has more than ten. Concord Space is sector 1 and the
 * sectors it is linked to. A free-port zone and a conflict zone each take about a twelfth of the cluster (ten sectors) in one piece,
 * grown from a random start, and the rest is open space.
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

    // embers and soot: a dark, warm look for a cluster of cooling stars
    'theme' => [
        'font' => 'humanist',
        'colors' => ['bg' => '#17120f', 'panel' => '#241b16', 'line' => '#4b3a30', 'text' => '#f0e7df', 'muted' => '#b5a498',
            'accent' => '#e8893e', 'ok' => '#8cc98b', 'bad' => '#e37b6b', 'warn' => '#e3b95c'],
    ],
];
